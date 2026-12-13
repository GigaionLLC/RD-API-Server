<?php

namespace Tests\Unit;

use App\Services\ClientConfigBuilder;
use App\Services\ClientConfigService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Client Config builder's output, exactly.
 *
 * The per-user blocks are the coordinator-tested scripts in resources/client-config/, so the
 * exact-output test compares them against that same file with the substitutions spelled out: if
 * a substitution drifts, this fails; if the template changes, both sides change together and the
 * script tests (ClientConfigBuilderScriptTest) stay the guard on behaviour.
 *
 * Adversarial values are checked by decoding, not by re-running the quoter: every `--option`
 * argument must be one shell word that decodes back to the value, and every TOML add line must
 * be a basic string that decodes back to it. That is the property that matters — a value cannot
 * leave its quotes, open a second table, or start a new line.
 */
class ClientConfigBuilderTest extends TestCase
{
    /** A selection that touches all three emittable tiers. */
    private const FIXED = [
        'enable-keyboard' => 'Y',
        'direct-access-port' => '21118',
        'whitelist' => '10.0.0.1 10.0.0.2',
        'theme' => 'dark',
        'view_only' => 'Y',
    ];

    public function test_the_output_covers_windows_linux_and_macos_in_that_order(): void
    {
        $output = (new ClientConfigBuilder)->build(self::FIXED, false);

        $this->assertSame(['windows', 'linux', 'macos'], array_keys($output));
        $this->assertSame(['windows' => 'Windows', 'linux' => 'Linux', 'macos' => 'macOS'], array_map(
            static fn (array $section): string => $section['label'],
            $output,
        ));

        // The keys of one tier are rendered in key order, whatever order they were submitted in.
        foreach (['windows', 'linux', 'macos'] as $os) {
            $this->assertSame(['settings', 'local', 'display'], array_column($output[$os]['blocks'], 'tier'));
        }
    }

    public function test_device_settings_commands_are_exact_for_every_shell(): void
    {
        $output = (new ClientConfigBuilder)->build(self::FIXED, false);

        $this->assertSame(
            '& "$env:ProgramFiles\RustDesk\rustdesk.exe" --option \'direct-access-port\' \'21118\''."\n"
            .'& "$env:ProgramFiles\RustDesk\rustdesk.exe" --option \'enable-keyboard\' \'Y\''."\n"
            .'& "$env:ProgramFiles\RustDesk\rustdesk.exe" --option \'whitelist\' \'10.0.0.1 10.0.0.2\'',
            $this->block($output, 'windows', 'settings')['body'],
        );

        $this->assertSame(
            "sudo rustdesk --option 'direct-access-port' '21118'\n"
            ."sudo rustdesk --option 'enable-keyboard' 'Y'\n"
            ."sudo rustdesk --option 'whitelist' '10.0.0.1 10.0.0.2'",
            $this->block($output, 'linux', 'settings')['body'],
        );

        $this->assertSame(
            "sudo /Applications/RustDesk.app/Contents/MacOS/rustdesk --option 'direct-access-port' '21118'\n"
            ."sudo /Applications/RustDesk.app/Contents/MacOS/rustdesk --option 'enable-keyboard' 'Y'\n"
            ."sudo /Applications/RustDesk.app/Contents/MacOS/rustdesk --option 'whitelist' '10.0.0.1 10.0.0.2'",
            $this->block($output, 'macos', 'settings')['body'],
        );
    }

    public function test_the_settings_block_names_the_strategy_route_and_the_deny_list_warning(): void
    {
        $blocks = (new ClientConfigBuilder)->build(['enable-keyboard' => 'Y', 'key' => 'PUBKEY'], false);

        $this->assertSame(
            [
                'A strategy can push enable-keyboard to these devices instead, which is usually easier than running this command.',
                ClientConfigService::strategyIgnoredWarning(['key']),
            ],
            $this->block($blocks, 'linux', 'settings')['notes'],
        );
    }

    public function test_the_per_user_scripts_are_the_tested_templates_with_only_the_substitutions(): void
    {
        $output = (new ClientConfigBuilder)->build(self::FIXED, false);

        $posix = (string) file_get_contents(resource_path('client-config/merge-posix.sh.tmpl'));
        $powershell = (string) file_get_contents(resource_path('client-config/merge-windows.ps1.tmpl'));

        $this->assertSame(strtr($posix, [
            '@@FILE_NAME@@' => 'RustDesk_local.toml',
            '@@FILE_EXPR@@' => '"${XDG_CONFIG_HOME:-$HOME/.config}/rustdesk/RustDesk_local.toml"',
            '@@ADD_LINES@@' => 'theme = "dark"',
            '@@REMOVE_KEYS@@' => "''",
        ]), $this->block($output, 'linux', 'local')['body']);

        $this->assertSame(strtr($powershell, [
            '@@FILE_NAME@@' => 'RustDesk_default.toml',
            '@@ADD_LINES@@' => 'view_only = "Y"',
            '@@REMOVE_KEYS_PS@@' => '',
        ]), $this->block($output, 'windows', 'display')['body']);

        $this->assertSame(strtr($posix, [
            '@@FILE_NAME@@' => 'RustDesk_default.toml',
            '@@FILE_EXPR@@' => '"$HOME/Library/Preferences/com.carriez.RustDesk/RustDesk_default.toml"',
            '@@ADD_LINES@@' => 'view_only = "Y"',
            '@@REMOVE_KEYS@@' => "''",
        ]), $this->block($output, 'macos', 'display')['body']);
    }

    public function test_a_local_selection_has_no_command_block_and_a_settings_selection_has_no_file_block(): void
    {
        $settingsOnly = (new ClientConfigBuilder)->build(['enable-keyboard' => 'Y'], false);
        foreach ($settingsOnly as $os => $section) {
            $this->assertSame(['settings'], array_column($section['blocks'], 'tier'), "Unexpected block for {$os}.");
        }

        $localOnly = (new ClientConfigBuilder)->build(['theme' => 'dark'], false);
        foreach ($localOnly as $os => $section) {
            $this->assertSame(['local'], array_column($section['blocks'], 'tier'), "Unexpected block for {$os}.");
        }

        $displayOnly = (new ClientConfigBuilder)->build(['view_only' => 'Y'], false);
        foreach ($displayOnly as $os => $section) {
            $this->assertSame(['display'], array_column($section['blocks'], 'tier'), "Unexpected block for {$os}.");
        }
    }

    public function test_an_empty_value_becomes_an_empty_option_argument_and_a_key_removal(): void
    {
        $output = (new ClientConfigBuilder)->build(['enable-keyboard' => '', 'theme' => '', 'view_only' => 'Y'], false);

        // The client removes the key when `--option <key> ''` is run.
        $this->assertSame(
            "sudo rustdesk --option 'enable-keyboard' ''",
            $this->block($output, 'linux', 'settings')['body'],
        );
        $this->assertSame(
            '& "$env:ProgramFiles\RustDesk\rustdesk.exe" --option \'enable-keyboard\' \'\'',
            $this->block($output, 'windows', 'settings')['body'],
        );

        // ... and the merge scripts cut it out of the [options] table.
        $this->assertStringContainsString("remove='theme'", $this->block($output, 'linux', 'local')['body']);
        $this->assertStringContainsString("remove='theme'", $this->block($output, 'macos', 'local')['body']);
        $this->assertStringContainsString('$remove = @(\'theme\')', $this->block($output, 'windows', 'local')['body']);
        $this->assertStringNotContainsString('theme = ', $this->block($output, 'linux', 'local')['body']);
    }

    public function test_a_removal_list_is_space_joined_for_posix_and_a_powershell_array_for_windows(): void
    {
        $output = (new ClientConfigBuilder)->build(['lang' => '', 'theme' => '', 'view_only' => 'Y'], false);

        $this->assertStringContainsString("remove='lang theme'", $this->block($output, 'linux', 'local')['body']);
        $this->assertStringContainsString('$remove = @(\'lang\',\'theme\')', $this->block($output, 'windows', 'local')['body']);
        $this->assertStringContainsString('$remove = @()', $this->block($output, 'windows', 'display')['body']);
    }

    public function test_the_file_paths_are_the_ones_documented_for_each_os(): void
    {
        $output = (new ClientConfigBuilder)->build(self::FIXED, false);

        $this->assertSame([
            'RustDesk2.toml — C:\Windows\ServiceProfiles\LocalService\AppData\Roaming\RustDesk\config\RustDesk2.toml',
            'RustDesk_local.toml — %APPDATA%\RustDesk\config\RustDesk_local.toml',
            'RustDesk_default.toml — %APPDATA%\RustDesk\config\RustDesk_default.toml',
        ], $output['windows']['paths']);

        $this->assertSame([
            'RustDesk2.toml — /root/.config/rustdesk/RustDesk2.toml',
            'RustDesk_local.toml — ${XDG_CONFIG_HOME:-$HOME/.config}/rustdesk/RustDesk_local.toml',
            'RustDesk_default.toml — ${XDG_CONFIG_HOME:-$HOME/.config}/rustdesk/RustDesk_default.toml',
        ], $output['linux']['paths']);

        $this->assertSame([
            'RustDesk2.toml — /var/root/Library/Preferences/com.carriez.RustDesk/RustDesk2.toml',
            'RustDesk_local.toml — $HOME/Library/Preferences/com.carriez.RustDesk/RustDesk_local.toml',
            'RustDesk_default.toml — $HOME/Library/Preferences/com.carriez.RustDesk/RustDesk_default.toml',
        ], $output['macos']['paths']);
    }

    public function test_a_secret_value_carries_the_do_not_paste_warning_on_every_os(): void
    {
        $output = (new ClientConfigBuilder)->build(['proxy-password' => 'hunter2'], true);

        foreach (['windows', 'linux', 'macos'] as $os) {
            $this->assertSame(ClientConfigBuilder::SECRET_WARNING, $output[$os]['secret_warning']);
        }
        $this->assertSame(
            'Contains a secret value: do not paste this into tickets or chat.',
            ClientConfigBuilder::SECRET_WARNING,
        );

        $clean = (new ClientConfigBuilder)->build(['proxy-password' => 'hunter2'], false);
        foreach (['windows', 'linux', 'macos'] as $os) {
            $this->assertNull($clean[$os]['secret_warning']);
        }
    }

    /**
     * @param  list<string>  $adversarial
     */
    #[DataProvider('adversarialValues')]
    public function test_every_adversarial_value_stays_inside_its_single_quoted_argument(string $value): void
    {
        $output = (new ClientConfigBuilder)->build(['whitelist' => $value, 'theme' => $value], false);

        $linux = $this->block($output, 'linux', 'settings')['body'];
        $this->assertStringStartsWith("sudo rustdesk --option 'whitelist' ", $linux);
        $this->assertSame($value, $this->decodePosixArgument(substr($linux, strlen("sudo rustdesk --option 'whitelist' "))));

        $windows = $this->block($output, 'windows', 'settings')['body'];
        $prefix = '& "$env:ProgramFiles\RustDesk\rustdesk.exe" --option \'whitelist\' ';
        $this->assertStringStartsWith($prefix, $windows);
        $this->assertSame($value, $this->decodePowerShellArgument(substr($windows, strlen($prefix))));

        $macos = $this->block($output, 'macos', 'settings')['body'];
        $macosPrefix = "sudo /Applications/RustDesk.app/Contents/MacOS/rustdesk --option 'whitelist' ";
        $this->assertStringStartsWith($macosPrefix, $macos);
        $this->assertSame($value, $this->decodePosixArgument(substr($macos, strlen($macosPrefix))));
    }

    /**
     * @param  list<string>  $adversarial
     */
    #[DataProvider('adversarialValues')]
    public function test_every_adversarial_value_stays_inside_its_toml_basic_string(string $value): void
    {
        $output = (new ClientConfigBuilder)->build(['theme' => $value], false);

        foreach (['linux', 'windows', 'macos'] as $os) {
            $body = $this->block($output, $os, 'local')['body'];
            $this->assertSame(1, preg_match('/^theme = (".*")$/m', $body, $matches), "No add line for {$os}.");
            $this->assertSame($value, $this->decodeTomlBasicString($matches[1]));
        }
    }

    /**
     * Values chosen for each quoting and escaping path: the POSIX single quote, the PowerShell
     * single quote, the TOML backslash and double quote, shell/PowerShell expansion syntax, and
     * the terminators of both here-documents (`RUSTDESK_OPTIONS`, `'@`).
     *
     * @return array<string, array{0: string}>
     */
    public static function adversarialValues(): array
    {
        return [
            'single quote' => ["it's"],
            'double quote' => ['say "hi"'],
            'backslash' => ['C:\\temp\\x'],
            'trailing backslash' => ['ends\\'],
            'command substitution' => ['$(id)'],
            'backticks' => ['`whoami`'],
            'semicolon and pipe' => ['a; b | c'],
            'ampersand and redirects' => ['a & b > /tmp/x'],
            'powershell variable' => ['$env:PATH'],
            'powershell backtick escape' => ['a`nb'],
            'percent and bang' => ['%PATH% !PATH!'],
            'posix here-doc terminator' => ['RUSTDESK_OPTIONS'],
            'powershell here-string terminator' => ["x'@y"],
            'toml table header' => ['[options]'],
            'toml comment' => ['# not a comment'],
            'unicode' => ['Grüße — ok'],
            'everything' => ["alpha; beta & gamma | delta ' \" \$(id) `whoami` %PATH% !PATH! \$env:PATH \\ end"],
        ];
    }

    public function test_a_value_can_never_start_a_new_line_inside_a_merge_script(): void
    {
        // A value with a real newline is refused (control characters, below); the interesting
        // case is the text that would end a here-document if it ever reached column 0.
        foreach (["x'@y", "a'@", 'RUSTDESK_OPTIONS', 'a\\'] as $value) {
            $output = (new ClientConfigBuilder)->build(['theme' => $value], false);

            $body = $this->block($output, 'windows', 'local')['body'];
            // The template's own terminator is the only one at the start of a line.
            $this->assertSame(1, substr_count($body, "\n'@"), 'A value started a PowerShell here-string terminator.');

            $posix = $this->block($output, 'linux', 'local')['body'];
            $this->assertSame(1, substr_count($posix, "\nRUSTDESK_OPTIONS"), 'A value closed the POSIX here-document.');
        }
    }

    public function test_control_characters_in_a_value_are_refused(): void
    {
        foreach (["first\nsecond", "first\rsecond", "bell\x07"] as $value) {
            try {
                (new ClientConfigBuilder)->build(['theme' => $value], false);
                $this->fail('A value with control characters was rendered.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_key_the_catalog_does_not_define_is_refused(): void
    {
        foreach (['not-a-key', 'enable keyboard', 'themes;id', '', '2fa;id'] as $key) {
            try {
                (new ClientConfigBuilder)->build([$key => 'x'], false);
                $this->fail("An unknown option key was rendered: {$key}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_builtin_or_other_key_is_refused_because_no_route_can_emit_it(): void
    {
        // hide-tray is builtin (a signed custom client only) and 2fa is in no 1.5.5 list at all.
        foreach (['hide-tray', '2fa', 'reg_recovery'] as $key) {
            try {
                (new ClientConfigBuilder)->build([$key => 'Y'], false);
                $this->fail("A key with no emittable route was rendered: {$key}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_empty_selection_renders_no_blocks_at_all(): void
    {
        $output = (new ClientConfigBuilder)->build([], false);

        foreach (['windows', 'linux', 'macos'] as $os) {
            $this->assertSame([], $output[$os]['blocks']);
            $this->assertSame([], $output[$os]['paths']);
            $this->assertNull($output[$os]['secret_warning']);
        }
    }

    public function test_a_comparison_refuses_a_tier_no_client_config_file_holds(): void
    {
        try {
            (new ClientConfigBuilder)->compare(['hide-tray' => 'Y'], 'builtin', [], 0);
            $this->fail('A comparison was built for a tier no client config file holds.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_a_comparison_covers_the_selected_keys_of_the_pasted_files_tier_only(): void
    {
        $comparison = (new ClientConfigBuilder)->compare(
            ['enable-keyboard' => 'Y', 'theme' => 'dark'],
            'local',
            ['theme' => 'light', 'enable-keyboard' => 'N', 'mystery-key' => 'x'],
            2,
        );

        $this->assertSame('RustDesk_local.toml', $comparison['file']);
        $this->assertSame(['theme'], array_column($comparison['rows'], 'key'));
        $this->assertSame('change', $comparison['rows'][0]['change']);
        $this->assertSame('light', $comparison['rows'][0]['current']);
        $this->assertSame('dark', $comparison['rows'][0]['new']);
        // A settings key pasted into a per-user file is named with its own file, never applied.
        $this->assertSame(['mystery-key'], $comparison['unknown']);
        $this->assertSame([['key' => 'enable-keyboard', 'file' => 'RustDesk2.toml']], $comparison['foreign']);
        $this->assertSame(2, $comparison['unparsed']);
    }

    /**
     * @param  array<string, array<string, mixed>>  $output
     * @return array<string, mixed>
     */
    private function block(array $output, string $os, string $tier): array
    {
        foreach ($output[$os]['blocks'] as $block) {
            if ($block['tier'] === $tier) {
                return $block;
            }
        }

        $this->fail("The {$os} output has no {$tier} block.");
    }

    /**
     * The value a POSIX shell would end up with: one run of single-quoted segments, where every
     * interior quote has to be written as the close-escape-reopen sequence '\''.
     */
    private function decodePosixArgument(string $argument): string
    {
        $this->assertMatchesRegularExpression('/\A\'(?:[^\']|\'\\\\\'\')*\'\z/', $argument, 'Not a single POSIX word.');

        return str_replace("'\\''", "'", substr($argument, 1, -1));
    }

    /**
     * The value PowerShell would end up with: one single-quoted string, where every interior
     * quote has to be doubled.
     */
    private function decodePowerShellArgument(string $argument): string
    {
        $this->assertMatchesRegularExpression('/\A\'(?:[^\']|\'\')*\'\z/', $argument, 'Not a single PowerShell string.');

        return str_replace("''", "'", substr($argument, 1, -1));
    }

    /**
     * The value a TOML parser would read from a basic string, where only \\ and \" are escapes.
     */
    private function decodeTomlBasicString(string $literal): string
    {
        // Every character is either not a backslash or quote, or one of the two valid escapes,
        // so an unescaped quote or a stray backslash fails here.
        $this->assertMatchesRegularExpression('/\A"(?:[^"\\\\]|\\\\["\\\\])*"\z/', $literal, 'Not a TOML basic string.');

        return str_replace(['\\"', '\\\\'], ['"', '\\'], substr($literal, 1, -1));
    }
}
