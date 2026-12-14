<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An enforced connection rule: may the subject (a user or a user group) reach the target
 * (a device, a device group, or every device)?
 *
 * Rules are evaluated in `priority` order (ascending, then id) and the first enabled rule that
 * matches both sides decides the outcome. When nothing matches, the configurable default action
 * applies — allow unless an administrator changes it. See AccessRuleService for the evaluator and
 * docs/access-rules.md for the enforcement story.
 */
#[Fillable([
    'name', 'action', 'priority', 'enabled', 'subject_user_id', 'subject_group_id',
    'target_device_id', 'target_device_group_id', 'control_role_id', 'note',
])]
class AccessRule extends Model
{
    use HasFactory;

    public const ACTION_ALLOW = 'allow';

    public const ACTION_DENY = 'deny';

    /**
     * @var array<int, string>
     */
    public const ACTIONS = [self::ACTION_ALLOW, self::ACTION_DENY];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'enabled' => 'boolean',
            'subject_user_id' => 'integer',
            'subject_group_id' => 'integer',
            'target_device_id' => 'integer',
            'target_device_group_id' => 'integer',
            'control_role_id' => 'integer',
        ];
    }

    /**
     * Evaluation order: lowest priority number first, oldest rule first on a tie. Applied in SQL
     * rather than in PHP so the evaluator reads one row and thousands of rules cost nothing.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInEvaluationOrder(Builder $query): Builder
    {
        return $query->orderBy('priority')->orderBy('id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('enabled', true);
    }

    public function isAllow(): bool
    {
        return $this->action === self::ACTION_ALLOW;
    }

    /**
     * True when the rule is not narrowed to one device or device group, i.e. it targets every
     * device. A rule with no subject is invalid and can never be produced by the console.
     */
    public function targetsAllDevices(): bool
    {
        return $this->target_device_id === null && $this->target_device_group_id === null;
    }

    /**
     * Display label for the subject, e.g. "Group: Helpdesk".
     */
    public function subjectLabel(): string
    {
        if ($this->subject_user_id !== null) {
            return 'User: '.$this->userName($this->subjectUser, (int) $this->subject_user_id);
        }

        if ($this->subject_group_id !== null) {
            return 'User group: '.$this->groupName($this->subjectGroup, (int) $this->subject_group_id);
        }

        return 'Nobody (no subject)';
    }

    /**
     * Display label for the target, e.g. "All devices".
     */
    public function targetLabel(): string
    {
        if ($this->target_device_id !== null) {
            return 'Device: '.$this->deviceName($this->targetDevice, (int) $this->target_device_id);
        }

        if ($this->target_device_group_id !== null) {
            return 'Device group: '.$this->deviceGroupName($this->targetDeviceGroup, (int) $this->target_device_group_id);
        }

        return 'All devices';
    }

    /**
     * The loaded (or absent) subject user's name, falling back to the raw id.
     *
     * The relations arrive as nullable parameters so the fallback stays honest: a rule may be
     * rendered without its relation eager-loaded, and a name is cosmetic where an id is not.
     */
    private function userName(?User $user, int $fallbackId): string
    {
        return $user->username ?? '#'.$fallbackId;
    }

    private function groupName(?Group $group, int $fallbackId): string
    {
        return $group->name ?? '#'.$fallbackId;
    }

    private function deviceGroupName(?DeviceGroup $group, int $fallbackId): string
    {
        return $group->name ?? '#'.$fallbackId;
    }

    private function deviceName(?Device $device, int $fallbackId): string
    {
        return $device?->alias ?: $device?->hostname ?: $device?->rustdesk_id ?: '#'.$fallbackId;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function subjectUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_user_id');
    }

    /**
     * @return BelongsTo<Group, $this>
     */
    public function subjectGroup(): BelongsTo
    {
        return $this->belongsTo(Group::class, 'subject_group_id');
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function targetDevice(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'target_device_id');
    }

    /**
     * @return BelongsTo<DeviceGroup, $this>
     */
    public function targetDeviceGroup(): BelongsTo
    {
        return $this->belongsTo(DeviceGroup::class, 'target_device_group_id');
    }

    /**
     * @return BelongsTo<ControlRole, $this>
     */
    public function controlRole(): BelongsTo
    {
        return $this->belongsTo(ControlRole::class);
    }
}
