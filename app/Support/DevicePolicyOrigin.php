<?php

namespace App\Support;

use App\Models\Device;
use App\Models\Strategy;
use App\Models\StrategyAssignment;
use Illuminate\Support\Collection;

/**
 * Where each device's policy comes from, for the devices list.
 *
 * The list has to say "Inherited (default)" on a row whose policy it is not: a server whose
 * default policy exists applies it to every device with no assignment of its own, and an
 * operator who cannot see that reads an empty cell as "no policy at all".
 *
 * The precedence is the one the heartbeat uses (device → user → device group → default, see
 * `App\Services\StrategyService`). It is repeated here as batched reads because that service
 * answers one device at a time, and this runs for twenty rows on every page load. The two are
 * held together by `DeviceListPolicyTest`, which compares this label with what the service
 * resolves; if the service's order changes, that test fails.
 *
 * The tier lives in its own table, not derived from `strategy_id`:
 * `strategy_assignments.target_type` = `user|device_group|device` (a device-level assignment can
 * also arrive as the `devices.strategy_id` shortcut, which the service tries first). A disabled
 * strategy counts as no strategy, exactly like the service.
 */
final class DevicePolicyOrigin
{
    /** A row per device: `id => ['name' => string, 'tier' => string|null, 'strategy_id' => int|null]`. */
    private array $resolved = [];

    /**
     * @param  Collection<int, Device>  $devices
     */
    public function __construct(Collection $devices)
    {
        $devices = $devices->keyBy('id');
        if ($devices->isEmpty()) {
            return;
        }

        /** @var array<int, StrategyAssignment> $byTarget */
        $byTarget = [];
        StrategyAssignment::query()
            ->whereIn('target_type', [StrategyAssignment::TARGET_DEVICE, StrategyAssignment::TARGET_USER, StrategyAssignment::TARGET_DEVICE_GROUP])
            ->where(function ($query) use ($devices): void {
                $query
                    ->where(fn ($inner) => $inner
                        ->where('target_type', StrategyAssignment::TARGET_DEVICE)
                        ->whereIn('target_id', $devices->keys()->all()))
                    ->orWhere(fn ($inner) => $inner
                        ->where('target_type', StrategyAssignment::TARGET_USER)
                        ->whereIn('target_id', $devices->pluck('user_id')->filter()->unique()->values()->all()))
                    ->orWhere(fn ($inner) => $inner
                        ->where('target_type', StrategyAssignment::TARGET_DEVICE_GROUP)
                        ->whereIn('target_id', $devices->pluck('device_group_id')->filter()->unique()->values()->all()));
            })
            ->orderBy('id')
            ->get()
            ->each(function (StrategyAssignment $assignment) use (&$byTarget): void {
                // First row wins for a target, which is what the service's `first()` does. Two
                // assignments for one target should not exist; if one does, both sides agree.
                $byTarget[$assignment->target_type.':'.$assignment->target_id] ??= $assignment;
            });

        $strategyIds = $devices->pluck('strategy_id')->filter()->all();
        foreach ($byTarget as $assignment) {
            $strategyIds[] = $assignment->strategy_id;
        }

        /** @var Collection<int, Strategy> $strategies */
        $strategies = Strategy::query()
            ->whereIn('id', array_values(array_unique($strategyIds)))
            ->where('enabled', true)
            ->get()
            ->keyBy('id');

        $default = Strategy::default();

        foreach ($devices as $id => $device) {
            $this->resolved[$id] = $this->resolve($device, $strategies, $byTarget, $default);
        }
    }

    /**
     * @return array{name: string, tier: string|null, strategy_id: int|null}
     */
    public function for(Device $device): array
    {
        return $this->resolved[$device->id]
            ?? ['name' => '', 'tier' => null, 'strategy_id' => null];
    }

    /**
     * The word for the tier, for a badge: "default" is the one worth naming out loud.
     */
    public function label(Device $device): string
    {
        $origin = $this->for($device);

        if ($origin['strategy_id'] === null) {
            return $origin['name'] === '' ? 'No policy' : 'Inherited (default)';
        }

        return match ($origin['tier']) {
            'device' => $origin['name'],
            'user' => 'Inherited (owner) · '.$origin['name'],
            'device_group' => 'Inherited (group) · '.$origin['name'],
            default => $origin['name'],
        };
    }

    /**
     * @param  Collection<int, Strategy>  $strategies
     * @param  array<string, StrategyAssignment>  $byTarget
     * @return array{name: string, tier: string|null, strategy_id: int|null}
     */
    private function resolve(Device $device, Collection $strategies, array $byTarget, ?Strategy $default): array
    {
        if ($device->strategy_id !== null) {
            $strategy = $strategies->get($device->strategy_id);
            if ($strategy !== null) {
                return ['name' => $strategy->name, 'tier' => 'device', 'strategy_id' => $strategy->id];
            }
        }

        $tiers = [
            ['device', $device->id],
            ['user', $device->user_id],
            ['device_group', $device->device_group_id],
        ];

        foreach ($tiers as [$type, $targetId]) {
            if (! $targetId) {
                continue;
            }

            $assignment = $byTarget[$type.':'.$targetId] ?? null;
            if ($assignment === null) {
                continue;
            }

            $strategy = $strategies->get($assignment->strategy_id);
            if ($strategy !== null) {
                return ['name' => $strategy->name, 'tier' => $type, 'strategy_id' => $strategy->id];
            }
        }

        if ($default !== null) {
            return ['name' => $default->name, 'tier' => null, 'strategy_id' => null];
        }

        return ['name' => '', 'tier' => null, 'strategy_id' => null];
    }
}
