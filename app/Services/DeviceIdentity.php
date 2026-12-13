<?php

namespace App\Services;

use App\Models\AuthToken;
use App\Models\Device;
use App\Models\DeviceIdentityChange;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What to do when a heartbeat or sysinfo upload arrives with a known RustDesk id but a different
 * uuid.
 *
 * A RustDesk id lives in the client's configuration and survives a reinstall; the uuid is derived
 * from the machine. So an OS reinstall produces exactly this shape, and refusing it (what the
 * server used to do, silently) leaves the device unable to report for good. Changing a uuid is
 * nevertheless an identity takeover if the device belongs to somebody, so it is allowed only when:
 *
 *  1. an administrator just reset the device identity (a bounded window — see REBIND_WINDOW_MINUTES),
 *  2. the device has no owner, so there is no account to take it from, or
 *  3. the request carries a valid bearer token belonging to that owner (a client, script or proxy
 *     that re-enrols the device after a rebuild; the stock client does not send one on heartbeat).
 *
 * Anything else is refused, recorded, and raised as an alarm (once per device and hour: the client
 * heartbeats every few seconds, and an alarm per heartbeat would be noise rather than a signal).
 * Nothing here is silent: an accepted change writes a `device_identity_changes` row and dispatches
 * the `device.rebound` webhook event.
 */
class DeviceIdentity
{
    /**
     * How long an administrator's "Reset device identity" stays open for the rebind upload.
     *
     * Long enough for a rebuilt machine to boot, install the client and check in; short enough that
     * a forgotten reset window closes on its own.
     */
    public const REBIND_WINDOW_MINUTES = 60;

    /** Alarm type recorded for a refused identity change. */
    public const ALARM_TYPE = 'device_identity_mismatch';

    public function __construct(
        private readonly AlarmService $alarms,
        private readonly WebhookService $webhooks,
    ) {}

    /**
     * Accept a new uuid for this device when that is allowed, and return the reason that allowed
     * it (`rebind` or `admin_reset`); return null when it is refused.
     *
     * The device is saved with its new uuid on success, so the caller can continue with the
     * heartbeat/sysinfo it was handling.
     */
    public function rebindIfAllowed(Device $device, string $uuid, string $source, Request $request): ?string
    {
        $reason = $this->reasonToAllow($device, $request);

        if ($reason === null) {
            $this->refuse($device, $uuid, $source, $request->ip());

            return null;
        }

        $oldUuid = (string) $device->uuid;
        $device->uuid = $uuid;

        // The window is one-shot: a reset opens exactly one rebind, so a device that is taken over
        // twice needs a second reset rather than inheriting the first window forever.
        if ($reason === DeviceIdentityChange::REASON_ADMIN_RESET) {
            $device->identity_reset_at = null;
        }

        $device->save();

        $this->record($device, $oldUuid, $uuid, $reason, $source, null, $request->ip());

        $this->webhooks->dispatch('device.rebound', [
            'peer_id' => (string) $device->rustdesk_id,
            'old_uuid' => $oldUuid,
            'new_uuid' => $uuid,
            'reason' => $reason,
            'ip' => $request->ip(),
        ]);

        return $reason;
    }

    /**
     * Open the rebind window for a device an administrator explicitly reset.
     *
     * The next heartbeat or sysinfo with a different uuid is accepted; nothing else changes, so the
     * device keeps its owner, group and strategy if the upload never arrives.
     */
    public function resetByAdministrator(Device $device, User $actor, ?string $ip): Device
    {
        $device->identity_reset_at = now();
        $device->save();

        $this->record(
            $device,
            (string) $device->uuid,
            null,
            DeviceIdentityChange::REASON_ADMIN_RESET,
            'console',
            (int) $actor->id,
            $ip,
        );

        return $device;
    }

    /**
     * Which reason allows this change, or null for none.
     */
    private function reasonToAllow(Device $device, Request $request): ?string
    {
        if ($this->resetWindowIsOpen($device)) {
            return DeviceIdentityChange::REASON_ADMIN_RESET;
        }

        if ($device->user_id === null) {
            return DeviceIdentityChange::REASON_REBIND;
        }

        return $this->ownerToken($device, $request) !== null
            ? DeviceIdentityChange::REASON_REBIND
            : null;
    }

    private function resetWindowIsOpen(Device $device): bool
    {
        $resetAt = $device->identity_reset_at;

        return $resetAt !== null && $resetAt->gt(now()->subMinutes(self::REBIND_WINDOW_MINUTES));
    }

    /**
     * Resolve the presented bearer token to its owner, when it is a valid token *of this device's
     * owner*. Anything else — another user's token, a revoked or expired one, one issued before a
     * password reset (credential_version), or one minted for a different device — proves nothing.
     */
    private function ownerToken(Device $device, Request $request): ?AuthToken
    {
        $token = $this->bearerToken($request);
        if ($token === null || $token === '') {
            return null;
        }

        /** @var AuthToken|null $authToken */
        $authToken = AuthToken::query()
            ->where('token_hash', AuthToken::hashToken($token))
            ->where('status', AuthToken::STATUS_ACTIVE)
            ->first();

        if ($authToken === null) {
            return null;
        }

        if ($authToken->expires_at !== null && Carbon::parse($authToken->expires_at)->isPast()) {
            return null;
        }

        /** @var User|null $user */
        $user = $authToken->user;

        if ($user === null || ! $user->isActive()) {
            return null;
        }

        if ((int) $authToken->credential_version !== max(1, (int) $user->credential_version)) {
            return null;
        }

        if ((int) $authToken->user_id !== (int) $device->user_id) {
            return null;
        }

        // A token minted for another device says nothing about this one.
        $boundDevice = trim((string) $authToken->rustdesk_id);
        if ($boundDevice !== '' && ! hash_equals($boundDevice, (string) $device->rustdesk_id)) {
            return null;
        }

        return $authToken;
    }

    private function bearerToken(Request $request): ?string
    {
        $header = (string) $request->header('Authorization', '');

        if (str_starts_with($header, 'Bearer ')) {
            return trim(substr($header, 7));
        }

        return $request->bearerToken();
    }

    /**
     * Record the refusal once per device and hour and raise the alarm once per device and hour.
     *
     * The client retries a refused heartbeat every few seconds, so an unthrottled alarm would bury
     * the signal it is meant to be; the throttle scope is the device plus the attempted uuid, so a
     * second attacker with a different uuid still gets its own alarm.
     */
    private function refuse(Device $device, string $uuid, string $source, ?string $ip): void
    {
        $key = 'rd:identity-refusal:'.$device->getKey().':'.hash('sha256', $uuid);

        if (! Cache::add($key, true, now()->addHour())) {
            return;
        }

        $this->record($device, (string) $device->uuid, $uuid, DeviceIdentityChange::REASON_REFUSED, $source, null, $ip);

        try {
            $this->alarms->raise(
                $device,
                (string) $device->rustdesk_id,
                self::ALARM_TYPE,
                'Identity change refused for '.$device->rustdesk_id
                    .': it reports a new uuid but the device belongs to '
                    .($device->user->username ?? 'another account')
                    .'. Reset the device identity in the console if this is a reinstall.',
                $ip,
            );
        } catch (Throwable) {
            // The refusal is the security decision; a mail/webhook failure must not undo it.
        }
    }

    private function record(
        Device $device,
        ?string $oldUuid,
        ?string $newUuid,
        string $reason,
        string $source,
        ?int $actorId,
        ?string $ip,
    ): void {
        try {
            DeviceIdentityChange::create([
                'device_id' => $device->getKey(),
                'rustdesk_id' => (string) $device->rustdesk_id,
                'old_uuid' => $oldUuid,
                'new_uuid' => $newUuid,
                'reason' => $reason,
                'source' => $source,
                'actor_user_id' => $actorId,
                'ip' => $ip,
            ]);
        } catch (Throwable) {
            // Audit of an already-decided change; never turn it into a client-visible failure.
        }
    }
}
