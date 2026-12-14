<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Access Control Layer 2 (docs/modernization/12-access-control-design.md): a named set of
 * in-session controller capabilities — what a session may *do* once it is connected, as opposed
 * to an access rule, which decides whether it connects at all.
 *
 * Attach one to an allow rule so the console records the intent. It is **not enforced yet**:
 * the RustDesk client 1.4.9–1.5.5 accepts these keys only as *device* strategy options pushed on
 * the controlled device's heartbeat, which cannot be scoped to the rule's subject (one device,
 * many controllers), and hbbs offers no per-connection permission message. See docs/access-rules.md.
 */
#[Fillable(['name', 'note', 'perms'])]
class ControlRole extends Model
{
    use HasFactory;

    /**
     * Whether a control role currently reaches the client. Kept as a constant so the UI, the
     * tester, and the docs cannot drift apart: flip this (and implement the transport) when a
     * client build accepts per-session permissions.
     */
    public const ENFORCED = false;

    /**
     * Capability keys stored in `perms`, in display order.
     *
     * @var array<string, string>
     */
    public const CAPABILITIES = [
        'keyboard_mouse' => 'Keyboard and mouse',
        'clipboard' => 'Clipboard',
        'file_transfer' => 'File transfer',
        'audio' => 'Audio',
        'terminal' => 'Terminal',
        'tunnel' => 'TCP tunnel',
        'restart' => 'Remote restart',
        'recording' => 'Session recording',
    ];

    /**
     * The client strategy option key each capability maps to, read from the RustDesk client's
     * own option catalogue (`libs/base/src/config/keys.rs` at 1.5.5). Unused while ENFORCED is
     * false; recorded here so a future device-scoped projection has one source of truth.
     *
     * @var array<string, string>
     */
    public const OPTION_KEYS = [
        'keyboard_mouse' => 'enable-keyboard',
        'clipboard' => 'enable-clipboard',
        'file_transfer' => 'enable-file-transfer',
        'audio' => 'enable-audio',
        'terminal' => 'enable-terminal',
        'tunnel' => 'enable-tunnel',
        'restart' => 'enable-remote-restart',
        'recording' => 'enable-record-session',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['perms' => 'array'];
    }

    /**
     * Whether the role grants a capability. Absent or non-boolean entries are denied, so a row
     * written by hand (or by an older release) can only ever narrow a session.
     */
    public function allows(string $capability): bool
    {
        $perms = (array) ($this->perms ?? []);

        return (bool) ($perms[$capability] ?? false);
    }

    /**
     * Capability keys the role grants, in the canonical order.
     *
     * @return list<string>
     */
    public function grantedCapabilities(): array
    {
        return array_values(array_filter(
            array_keys(self::CAPABILITIES),
            fn (string $capability): bool => $this->allows($capability),
        ));
    }

    /**
     * The full `perms` map a form should show: every capability key with a strict boolean.
     *
     * @return array<string, bool>
     */
    public function permissionMap(): array
    {
        $map = [];
        foreach (array_keys(self::CAPABILITIES) as $capability) {
            $map[$capability] = $this->allows($capability);
        }

        return $map;
    }

    /**
     * The strategy options this role would push for a device, e.g. `['enable-keyboard' => 'N']`.
     * Not wired into StrategyService while ENFORCED is false — a device-wide projection would
     * restrict every controller of that device, not just the rule's subject.
     *
     * @return array<string, string>
     */
    public function strategyOptions(): array
    {
        $options = [];
        foreach (self::OPTION_KEYS as $capability => $key) {
            $options[$key] = $this->allows($capability) ? 'Y' : 'N';
        }

        return $options;
    }

    /**
     * The honest one-line status the console shows next to the feature.
     */
    public static function enforcementNotice(): string
    {
        return 'Not enforced yet: RustDesk clients 1.4.9–1.5.5 accept these permissions only as a '
            .'device-wide pushed policy, which cannot be limited to the rule\'s user or group. '
            .'The set is recorded and shown to operators, and applied when a client build accepts '
            .'per-session permissions.';
    }

    /**
     * @return HasMany<AccessRule, $this>
     */
    public function accessRules(): HasMany
    {
        return $this->hasMany(AccessRule::class);
    }
}
