<?php

namespace App\Services;

use App\Models\AuditConn;
use App\Models\Device;
use App\Models\User;
use App\Support\AccessDecision;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Soft enforcement of the access rules on a session that a controlled device just reported.
 *
 * The RustDesk client is already connected by the time the controlled peer posts `/api/audit/conn`:
 * hbbs is the only component that sees a connection before it starts, and the API server is not in
 * that path. What the API server *can* do is reuse the console's force-disconnect channel — the
 * `disconnect` array delivered on the device's next heartbeat (`rd:disconnect:<peer id>`), which the
 * client honours by closing the listed connection ids. So a denied session is closed at the next
 * heartbeat rather than refused up front; docs/access-rules.md states that limit.
 *
 * Attribution is the other half of the problem. The audit payload carries the controller's peer id
 * and display name, and an opaque `conn_audit_ref` minted by hbbs. No account bearer rides along.
 * The controller is therefore resolved by peer id to an enrolled device's owner; when that fails the
 * session is left alone (not denied) and nothing is recorded, because an unknown controller is not
 * evidence of a violation.
 */
class SessionAccessEnforcer
{
    /**
     * Alarm type recorded for a session the rules denied. Shows on Alerts and fans out to the
     * configured webhooks like every other alarm.
     */
    public const ALARM_TYPE = 'access_rule_denied';

    /**
     * Keep a queued disconnect long enough to survive one missed heartbeat.
     */
    private const DISCONNECT_TTL_MINUTES = 5;

    public function __construct(
        private readonly AccessRuleService $rules,
        private readonly AlarmService $alarms,
    ) {}

    /**
     * Evaluate the rules for a newly reported session and queue a disconnect when it is denied.
     *
     * The returned decision is the evaluator's own object, so a caller (and a test) can compare it
     * with what the console tester reports for the same pair.
     */
    public function enforce(AuditConn $audit, Device $device): AccessDecision
    {
        $user = $this->resolveController($audit);

        $decision = $user === null
            ? $this->rules->evaluateUnattributed($device)
            : $this->rules->evaluate($user, $device);

        if ($decision->allowed) {
            return $decision;
        }

        $this->queueDisconnect((string) $audit->peer_id, (int) $audit->conn_id);
        $this->raiseDeniedAlarm($audit, $device, $decision);

        return $decision;
    }

    /**
     * The account behind the controlling client, or null when it cannot be established.
     *
     * 1. The controller's peer id, when that device is enrolled here and has an owner.
     * 2. `conn_audit_ref` is the controller-account token hbbs mints (`docs/modernization/02-client-api-contract.md`
     *    §8.1, PR #15407). Resolving it needs hbbs-side token generation plus an identity cache, which
     *    the open-source rendezvous server does not provide, so it is stored and not consulted here.
     *
     * The display name in the payload is the controller's hostname, not an account name, so it is
     * never matched against usernames: a machine called "alice" must not inherit alice's reach.
     */
    public function resolveController(AuditConn $audit): ?User
    {
        $peerId = trim((string) $audit->from_peer);
        if ($peerId === '') {
            return null;
        }

        $ownerId = Device::query()->where('rustdesk_id', $peerId)->value('user_id');
        if ($ownerId === null) {
            return null;
        }

        $user = User::query()->find($ownerId);

        return $user instanceof User && $user->isActive() ? $user : null;
    }

    private function queueDisconnect(string $peerId, int $connId): void
    {
        $key = 'rd:disconnect:'.$peerId;
        $queued = array_map('intval', (array) Cache::get($key, []));
        $queued[] = $connId;

        Cache::put($key, array_values(array_unique($queued)), now()->addMinutes(self::DISCONNECT_TTL_MINUTES));
    }

    private function raiseDeniedAlarm(AuditConn $audit, Device $device, AccessDecision $decision): void
    {
        $controller = trim((string) $audit->from_name) !== ''
            ? ' from '.$audit->from_name
            : ' from peer '.((string) $audit->from_peer);

        $message = sprintf(
            'Session %s%s was denied by the connection rules: %s Disconnect queued for the next heartbeat.',
            (string) $audit->session_id,
            $controller,
            $decision->reason,
        );

        try {
            $this->alarms->raise(
                $device,
                (string) $audit->peer_id,
                self::ALARM_TYPE,
                $message,
                $audit->ip,
            );
        } catch (Throwable $e) {
            // The audit row and the queued disconnect are the security-relevant record; a failed
            // notification must not undo them (nor break the client's fire-and-forget request).
            Log::error('Access rule alarm failed', [
                'peer_id' => (string) $audit->peer_id,
                'error' => $e->getMessage(),
            ]);
        }

        Log::warning('Access rule denied a session', [
            'peer_id' => (string) $audit->peer_id,
            'conn_id' => (int) $audit->conn_id,
            'rule_id' => $decision->matchedRule?->id,
            'rule_name' => $decision->matchedRule?->name,
        ]);
    }
}
