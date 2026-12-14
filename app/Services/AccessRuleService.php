<?php

namespace App\Services;

use App\Models\AccessRule;
use App\Models\Device;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\AccessDecision;
use InvalidArgumentException;

/**
 * The one evaluator for connection rules — used by the session enforcement path and by the
 * console's "can user X reach device Y?" tester, so the two cannot disagree.
 *
 * Order (docs/access-rules.md):
 *   1. the subject must match — the user themself, or the user's group;
 *   2. the target must match — the device, the device's group, or "all devices";
 *   3. the first enabled rule in `priority` order (then id) decides allow/deny;
 *   4. with no match, the configurable default action applies — allow unless an administrator
 *      changes it, so installing this release never closes an existing deployment's connections.
 *
 * A user's group is a single `users.group_id`, so a rule's subject is either that user or that
 * group. Administrators are subject to the rules like anyone else: the rules describe reachability
 * of devices, not console authority, and an administrator who needs an exception adds an allow
 * rule above the deny.
 */
class AccessRuleService
{
    /**
     * System settings key holding the default action ('allow' | 'deny').
     */
    public const DEFAULT_ACTION_SETTING = 'access_rules.default_action';

    public function defaultAction(): string
    {
        $value = SystemSetting::query()
            ->where('key', self::DEFAULT_ACTION_SETTING)
            ->value('value');

        return $value === AccessRule::ACTION_DENY ? AccessRule::ACTION_DENY : AccessRule::ACTION_ALLOW;
    }

    public function setDefaultAction(string $action): void
    {
        if (! in_array($action, AccessRule::ACTIONS, true)) {
            throw new InvalidArgumentException('Unknown access rule default action.');
        }

        SystemSetting::updateOrCreate(
            ['key' => self::DEFAULT_ACTION_SETTING],
            ['name' => 'Access rules default action', 'value' => $action],
        );
    }

    /**
     * The enabled rule that decides this pair, or null when the default action applies.
     *
     * The subject and target predicates run in SQL, so evaluation reads at most one row however
     * many rules the deployment holds.
     */
    public function matchingRule(User $user, Device $device): ?AccessRule
    {
        return AccessRule::query()
            ->enabled()
            ->inEvaluationOrder()
            ->where(function ($query) use ($user): void {
                $query->where('subject_user_id', $user->id);

                if ($user->group_id !== null) {
                    $query->orWhere('subject_group_id', $user->group_id);
                }
            })
            ->where(function ($query) use ($device): void {
                // No target columns = every device.
                $query->where(function ($all): void {
                    $all->whereNull('target_device_id')->whereNull('target_device_group_id');
                })
                    ->orWhere('target_device_id', $device->id);

                if ($device->device_group_id !== null) {
                    $query->orWhere('target_device_group_id', $device->device_group_id);
                }
            })
            ->with('controlRole')
            ->first();
    }

    /**
     * Evaluate one (user, device) pair. The tester calls this; so does enforcement.
     */
    public function evaluate(User $user, Device $device): AccessDecision
    {
        $subjectLabel = $this->subjectLabel($user);
        $targetLabel = $this->targetLabel($device);

        $rule = $this->matchingRule($user, $device);
        if ($rule !== null) {
            return AccessDecision::byRule($rule, $subjectLabel, $targetLabel);
        }

        return AccessDecision::byDefaultAction($this->defaultAction(), $subjectLabel, $targetLabel);
    }

    /**
     * The decision for a session whose connecting account could not be attributed.
     */
    public function evaluateUnattributed(Device $device): AccessDecision
    {
        return AccessDecision::unattributed('Unknown user', $this->targetLabel($device));
    }

    /**
     * Human label for a subject, matching how the console names the pair.
     */
    public function subjectLabel(User $user): string
    {
        return 'User: '.$user->username;
    }

    /**
     * Human label for a target device.
     */
    public function targetLabel(Device $device): string
    {
        $name = $device->alias ?: $device->hostname ?: $device->rustdesk_id;

        return 'Device: '.$name.' ('.$device->rustdesk_id.')';
    }
}
