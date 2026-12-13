<?php

namespace App\Services;

use App\Models\InstallShareEvent;
use App\Models\InstallShareLink;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Public install links (`/s/<token>`): the server-wide switch, issuing and revoking a link, and
 * the one path that decides whether a presented token may show anything.
 *
 * Three properties matter here:
 *
 * - **A token is never stored in a readable form.** Only its SHA-256 digest is persisted, and the
 *   plaintext leaves this class exactly once, to the administrator who created it.
 * - **The view counter is the gate.** Claiming a view is one conditional `UPDATE … SET views + 1`
 *   that also re-checks the deadline, the revocation and the view ceiling. A row that cannot be
 *   claimed is indistinguishable from one that never existed, so a link that expires, is revoked
 *   or runs out of views starts returning the same 404 an unknown token does — and two readers
 *   arriving for the last allowed view cannot both get in.
 * - **Every outcome is audited.** Created, revoked and viewed each write an `install_share_events`
 *   row; the visitor's row carries their address and no user, which is all an anonymous view has.
 */
final class InstallShareService
{
    /** How long a share link may live, in hours, keyed by the console's preset. */
    public const LIFETIME_PRESETS = [
        '1h' => ['label' => '1 hour', 'hours' => 1],
        '6h' => ['label' => '6 hours', 'hours' => 6],
        '12h' => ['label' => '12 hours', 'hours' => 12],
        '1d' => ['label' => '1 day', 'hours' => 24],
        '3d' => ['label' => '3 days', 'hours' => 72],
        '7d' => ['label' => '7 days', 'hours' => 168],
        '14d' => ['label' => '14 days', 'hours' => 336],
        '30d' => ['label' => '30 days', 'hours' => 720],
    ];

    /** The preset that means "use the date the administrator typed instead". */
    public const PRESET_DATE = 'date';

    /** Whether public install links may be opened at all. Off unless an administrator turns it on. */
    public function enabled(): bool
    {
        $value = SystemSetting::query()->where('key', InstallShareLink::SETTING_ENABLED)->value('value');

        return (string) $value === '1';
    }

    public function setEnabled(bool $enabled): void
    {
        SystemSetting::updateOrCreate(
            ['key' => InstallShareLink::SETTING_ENABLED],
            ['name' => 'Public install links', 'value' => $enabled ? '1' : '0'],
        );
    }

    /**
     * The deadline for a preset, or null for the date preset (which the caller supplies).
     */
    public static function expiryForPreset(string $preset): ?Carbon
    {
        $hours = self::LIFETIME_PRESETS[$preset]['hours'] ?? null;

        return $hours === null ? null : now()->addHours($hours);
    }

    /**
     * The deadline for an exact date: the end of that day, so "expires on the 5th" stays usable
     * through the 5th rather than dying at midnight as it begins.
     */
    public static function expiryForDate(string $date): ?Carbon
    {
        $parsed = Carbon::parse($date);

        return $parsed->endOfDay();
    }

    /**
     * Issue a link. The returned plaintext token is the only time it ever exists outside a hash.
     *
     * @param  array{label?: string|null, expires_at: Carbon, max_views?: int|null}  $attributes
     * @return array{link: InstallShareLink, token: string}
     */
    public function issue(User $actor, array $attributes, ?string $ip = null): array
    {
        $token = InstallShareLink::newToken();

        $link = new InstallShareLink([
            'label' => $attributes['label'] ?? null,
            'created_by' => $actor->id,
            'expires_at' => $attributes['expires_at'],
            'max_views' => $attributes['max_views'] ?? null,
        ]);
        $link->token = $token;
        $link->save();

        InstallShareEvent::create([
            'install_share_link_id' => $link->id,
            'event' => InstallShareEvent::CREATED,
            'user_id' => $actor->id,
            'ip' => $ip,
        ]);

        return ['link' => $link, 'token' => $token];
    }

    public function revoke(User $actor, InstallShareLink $link, ?string $ip = null): void
    {
        if ($link->revoked_at === null) {
            $link->forceFill(['revoked_at' => now()])->save();

            InstallShareEvent::create([
                'install_share_link_id' => $link->id,
                'event' => InstallShareEvent::REVOKED,
                'user_id' => $actor->id,
                'ip' => $ip,
            ]);
        }
    }

    /**
     * Claim one view of a presented token, or null when nothing may be shown.
     *
     * Null covers every refusal — sharing switched off, unknown token, revoked, expired, view
     * ceiling reached — and the caller must answer all of them with the same 404 so a visitor
     * cannot tell which one they hit.
     */
    public function claimView(string $token, ?string $ip = null): ?InstallShareLink
    {
        if (! $this->enabled()) {
            return null;
        }

        $link = InstallShareLink::query()
            ->where('token_hash', InstallShareLink::hashToken($token))
            ->first();

        if ($link === null) {
            return null;
        }

        $claimed = DB::table('install_share_links')
            ->where('id', $link->id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->where(function ($query): void {
                $query->whereNull('max_views')->orWhereColumn('views', '<', 'max_views');
            })
            ->update([
                'views' => DB::raw('views + 1'),
                'last_viewed_at' => now(),
            ]);

        if ($claimed !== 1) {
            return null;
        }

        $link->refresh();

        InstallShareEvent::create([
            'install_share_link_id' => $link->id,
            'event' => InstallShareEvent::VIEWED,
            'user_id' => null,
            'ip' => $ip,
        ]);

        return $link;
    }
}
