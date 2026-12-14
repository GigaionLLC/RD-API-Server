<?php

namespace App\Services;

use App\Models\Device;
use App\Models\User;
use App\Support\ClientVersion;
use Illuminate\Support\Facades\DB;

/**
 * How many devices would ignore a policy key that a 1.5.3+ client strips out of a server push.
 *
 * The editor already says *that* a key is ignored; saying *how many* turns a warning into a
 * decision. "Ignored since 1.5.3" on a fleet that is entirely 1.5.5 means the control does
 * nothing at all; the same label on a fleet that is half 1.4.9 means it still reaches half the
 * machines, at install time only for the rest.
 *
 * One grouped query over `devices.version` — the distinct values, not the rows — feeds every key.
 * The same admin scope as the editor applies, so a delegated editor is told about the devices
 * they can see rather than the whole fleet.
 */
class DenyListedKeyImpact
{
    public function __construct(private readonly AdminScopeService $scope) {}

    /**
     * @return array{
     *     total: int,
     *     unknown: int,
     *     affected: array<string, array{since: string, devices: int}>
     * }
     */
    public function for(User $actor, string $permission): array
    {
        $rows = $this->scope->scopeDevices(Device::query(), $actor, $permission)
            ->select('version', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('version')
            ->pluck('aggregate', 'version');

        $total = 0;
        $unknown = 0;
        /** @var array<string, int> $versions */
        $versions = [];

        foreach ($rows as $version => $count) {
            $count = (int) $count;
            $total += $count;

            $normalized = ClientVersion::normalize(is_string($version) ? $version : (string) $version);
            if ($normalized === null) {
                $unknown += $count;

                continue;
            }

            $versions[$normalized] = ($versions[$normalized] ?? 0) + $count;
        }

        $affected = [];
        foreach (ClientConfigService::STRATEGY_IGNORED_SINCE as $key => $since) {
            $devices = 0;
            foreach ($versions as $version => $count) {
                if (version_compare($version, $since, '>=')) {
                    $devices += $count;
                }
            }

            $affected[(string) $key] = ['since' => $since, 'devices' => $devices];
        }

        return ['total' => $total, 'unknown' => $unknown, 'affected' => $affected];
    }
}
