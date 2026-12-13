<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\User;
use App\Services\ClientConfigBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The builder's POST: who may use it, what it accepts, and what it refuses.
 *
 * The output is generated from the request only (no strategy, no stored value), it can carry a
 * secret, and it is a set of commands a user will paste into a shell — so every value is
 * validated against its catalog type before it is rendered, the response is never cached, and a
 * rejected submission never echoes a secret or an unrecognised key back into the page.
 */
class ClientConfigBuilderTest extends TestCase
{
    use RefreshDatabase;

    private ?User $adminUser = null;

    /** @var array<string, User> */
    private array $delegateUsers = [];

    private function admin(): User
    {
        return $this->adminUser ??= User::create([
            'username' => 'admin', 'password' => 'secret12345',
            'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);
    }

    /**
     * A delegated console user holding exactly the given permissions.
     *
     * @param  list<string>  $perms
     */
    private function delegate(array $perms): User
    {
        $cacheKey = implode(',', $perms);
        if (isset($this->delegateUsers[$cacheKey])) {
            return $this->delegateUsers[$cacheKey];
        }

        $role = AdminRole::create([
            'name' => 'Delegate',
            'type' => AdminRole::TYPE_INDIVIDUAL,
            'scope' => [],
            'perms' => $perms,
        ]);
        $user = User::create([
            'username' => 'delegate', 'password' => 'secret12345',
            'is_admin' => false, 'status' => User::STATUS_NORMAL,
        ]);
        $user->adminRoles()->attach($role);

        return $this->delegateUsers[$cacheKey] = $user;
    }

    private function rowFor(string $html, string $key): string
    {
        $start = strpos($html, 'data-key="'.e($key).'"');
        $this->assertNotFalse($start, "The options page has no row for {$key}.");

        return substr($html, (int) $start, (int) strpos($html, '</tr>', (int) $start) - (int) $start);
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

    public function test_a_holder_of_deploy_view_can_build_commands(): void
    {
        $response = $this->actingAs($this->delegate(['deploy.view']))
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard', 'whitelist'],
                'values' => ['enable-keyboard' => 'Y', 'whitelist' => '10.0.0.1 10.0.0.2'],
            ])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('Expires', '0')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $response
            ->assertSee('Commands and file edits')
            ->assertSee('sudo rustdesk --option &#039;enable-keyboard&#039; &#039;Y&#039;', false)
            ->assertSee('sudo rustdesk --option &#039;whitelist&#039; &#039;10.0.0.1 10.0.0.2&#039;', false)
            ->assertSee('RustDesk_local.toml', false);
    }

    public function test_the_route_is_a_post_behind_deploy_view(): void
    {
        $route = Route::getRoutes()->getByName('admin.client-config.build');

        $this->assertNotNull($route);
        $this->assertSame(url('/admin/client-config/options'), route('admin.client-config.build'));
        $this->assertSame(['POST'], $route->methods());
        $this->assertContains('web', $route->gatherMiddleware());
        $this->assertContains('permission:deploy.view', $route->gatherMiddleware());
    }

    public function test_a_user_without_deploy_view_is_forbidden(): void
    {
        $this->actingAs($this->delegate(['devices.view']))
            ->post(route('admin.client-config.build'), ['include' => ['enable-keyboard'], 'values' => []])
            ->assertForbidden();
    }

    public function test_a_guest_is_redirected_to_the_console_login(): void
    {
        $this->post(route('admin.client-config.build'), ['include' => ['enable-keyboard']])
            ->assertRedirect('/admin/login');
    }

    public function test_an_unknown_key_is_rejected_and_never_echoed_back(): void
    {
        $hostile = 'not-a-key"><script>alert(1)</script>';

        $response = $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => [$hostile],
                'values' => [$hostile => 'x'],
            ])
            ->assertRedirect(route('admin.client-config.options'))
            // The message states the rule and repeats no part of the request.
            ->assertSessionHasErrors(['include.0' => 'Only a client option the builder can emit may be included.']);

        // Nothing about the raw key is flashed back for the form to re-render — not the
        // selection, not the value, not the error bag.
        $this->assertSame([], session('_old_input.include'));
        $this->assertSame([], session('_old_input.values'));
        $this->assertStringNotContainsString($hostile, serialize(session()->all()));
    }

    public function test_a_builtin_or_other_key_is_rejected(): void
    {
        // hide-tray is builtin (a signed custom client only); 2fa is in no 1.5.5 list.
        foreach (['hide-tray', '2fa'] as $key) {
            $this->actingAs($this->admin())
                ->post(route('admin.client-config.build'), [
                    'include' => [$key],
                    'values' => [$key => 'Y'],
                ])
                ->assertRedirect(route('admin.client-config.options'))
                ->assertSessionHasErrors('include.0');
        }
    }

    public function test_a_bool_value_must_be_y_n_or_empty(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => ['enable-keyboard' => 'true'],
            ])
            ->assertRedirect(route('admin.client-config.options'))
            ->assertSessionHasErrors('values.enable-keyboard')
            ->assertSessionHasErrors(['values.enable-keyboard' => 'Choose Y or N, or leave the field on "Not set" to remove the key.']);
    }

    public function test_a_choice_value_must_be_one_of_the_catalog_choices(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['access-mode'],
                'values' => ['access-mode' => 'everything'],
            ])
            ->assertRedirect(route('admin.client-config.options'))
            ->assertSessionHasErrors('values.access-mode');
    }

    public function test_a_number_value_must_be_digits_with_an_optional_decimal_part(): void
    {
        // 0123 has a leading zero, -1 is signed, 1e3 is exponential, 21116a is not a number.
        foreach (['0123', '-1', '1e3', '21116a', '2,116'] as $bad) {
            $this->actingAs($this->admin())
                ->post(route('admin.client-config.build'), [
                    'include' => ['direct-access-port'],
                    'values' => ['direct-access-port' => $bad],
                ])
                ->assertRedirect(route('admin.client-config.options'))
                ->assertSessionHasErrors('values.direct-access-port');
        }

        // Valid forms still pass, including a decimal and 0.
        foreach (['0', '21116', '1.5'] as $good) {
            $this->actingAs($this->admin())
                ->post(route('admin.client-config.build'), [
                    'include' => ['direct-access-port'],
                    'values' => ['direct-access-port' => $good],
                ])
                ->assertOk();
        }
    }

    public function test_a_value_with_control_characters_or_more_than_1024_characters_is_rejected(): void
    {
        foreach (["first\nsecond", "first\rsecond", str_repeat('a', 1025)] as $bad) {
            $this->actingAs($this->admin())
                ->post(route('admin.client-config.build'), [
                    'include' => ['whitelist'],
                    'values' => ['whitelist' => $bad],
                ])
                ->assertRedirect(route('admin.client-config.options'))
                ->assertSessionHasErrors('values.whitelist');
        }

        // Exactly 1024 characters is still accepted.
        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['whitelist'],
                'values' => ['whitelist' => str_repeat('a', 1024)],
            ])
            ->assertOk();
    }

    public function test_a_selection_of_more_than_200_entries_is_rejected(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => array_fill(0, 201, 'enable-keyboard'),
                'values' => ['enable-keyboard' => 'Y'],
            ])
            ->assertRedirect(route('admin.client-config.options'))
            ->assertSessionHasErrors('include');
    }

    public function test_an_empty_value_is_accepted_and_emits_a_key_removal(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard', 'theme'],
                // The browser sends an empty select/input as an empty string.
                'values' => ['enable-keyboard' => '', 'theme' => ''],
            ])
            ->assertOk()
            ->assertSee('sudo rustdesk --option &#039;enable-keyboard&#039; &#039;&#039;', false)
            ->assertSee('remove=&#039;theme&#039;', false);
    }

    public function test_a_delegated_admin_cannot_include_a_full_admin_only_key(): void
    {
        $delegate = $this->delegate(['deploy.view']);

        $content = (string) $this->actingAs($delegate)
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->getContent();

        $row = $this->rowFor($content, 'proxy-url');
        $this->assertStringContainsString('Only a full administrator can set this', $row);
        $this->assertStringContainsString('disabled', $row);

        // ... and the server rejects it even when the control is bypassed.
        $this->actingAs($delegate)
            ->post(route('admin.client-config.build'), [
                'include' => ['proxy-url'],
                'values' => ['proxy-url' => 'socks5://10.0.0.1:1080'],
            ])
            ->assertRedirect(route('admin.client-config.options'))
            ->assertSessionHasErrors('include.0')
            ->assertSessionHasErrors(['include.0' => 'Only a full administrator can set proxy-url.']);

        $this->actingAs($delegate)
            ->get(route('admin.client-config.options'))
            ->assertDontSee('--option \'proxy-url\'', false);
    }

    public function test_an_unrestricted_administrator_can_include_a_full_admin_only_key(): void
    {
        $html = (string) $this->actingAs($this->admin())
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->getContent();

        $row = $this->rowFor($html, 'proxy-url');
        $this->assertStringNotContainsString('Only a full administrator can set this', $row);
        $this->assertStringNotContainsString('disabled', $row);

        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['proxy-url'],
                'values' => ['proxy-url' => 'socks5://10.0.0.1:1080'],
            ])
            ->assertOk()
            ->assertSee('sudo rustdesk --option &#039;proxy-url&#039; &#039;socks5://10.0.0.1:1080&#039;', false);
    }

    public function test_a_sensitive_value_only_appears_in_the_output(): void
    {
        $secret = 's3cr3t-Pa55word';

        $response = $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['proxy-password'],
                'values' => ['proxy-password' => $secret],
            ])
            ->assertOk();

        $response
            // Blade escapes the quotes inside the <code> block; the value itself is untouched.
            ->assertSee('sudo rustdesk --option &#039;proxy-password&#039; &#039;'.$secret.'&#039;', false)
            ->assertSee('&amp; &quot;$env:ProgramFiles\RustDesk\rustdesk.exe&quot; --option &#039;proxy-password&#039; &#039;'.$secret.'&#039;', false)
            ->assertDontSee('value="'.$secret.'"', false)
            ->assertSee('Contains a secret value: do not paste this into tickets or chat.');

        $html = (string) $response->getContent();

        // One command line per OS block is the only place the value may appear: not in the
        // re-rendered form, not in an attribute, not in the script.
        $this->assertSame(3, substr_count($html, $secret));
        $this->assertMatchesRegularExpression('/name="values\[proxy-password\]" value=""/', $html);
        $this->assertSame(
            3,
            substr_count($html, ClientConfigBuilder::SECRET_WARNING),
            'Every OS block that carries a secret warns about it.',
        );
    }

    public function test_a_rejected_submission_does_not_flash_a_sensitive_value(): void
    {
        $secret = 's3cr3t-Pa55word';

        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['proxy-password', 'enable-keyboard'],
                'values' => ['proxy-password' => $secret, 'enable-keyboard' => 'maybe'],
            ])
            ->assertRedirect(route('admin.client-config.options'))
            ->assertSessionHasErrors('values.enable-keyboard')
            ->assertSessionMissing('_old_input.values.proxy-password');

        $this->actingAs($this->admin())
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->assertDontSee($secret, false)
            // The rest of the submission is restored, so the operator can fix the one field.
            ->assertSee('name="values[enable-keyboard]"', false);
    }

    public function test_the_generated_output_is_escaped(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['whitelist'],
                'values' => ['whitelist' => '<script>alert(1)</script>'],
            ])
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_a_built_selection_is_kept_in_the_form(): void
    {
        $html = (string) $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard', 'theme'],
                'values' => ['enable-keyboard' => 'N', 'theme' => 'light'],
            ])
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/name="include\[\]" value="enable-keyboard"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/name="values\[theme\]" value="light"/', $html);
        $this->assertMatchesRegularExpression('/<option value="N" selected>/', $html);
    }

    public function test_values_for_keys_that_were_not_included_are_ignored(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => [
                    'enable-keyboard' => 'Y',
                    'theme' => 'midnight-theme',
                    'proxy-password' => 'not-included-secret',
                ],
            ])
            ->assertOk()
            ->assertSee('--option &#039;enable-keyboard&#039; &#039;Y&#039;', false)
            ->assertDontSee('midnight-theme', false)
            ->assertDontSee('not-included-secret', false);
    }

    public function test_an_empty_selection_renders_the_page_without_output(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertDontSee('Commands and file edits')
            ->assertSee('No option was selected');
    }

    public function test_the_form_only_offers_controls_for_settable_keys(): void
    {
        $html = (string) $this->actingAs($this->admin())
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('method="POST" action="'.route('admin.client-config.build').'"', $html);
        $this->assertStringContainsString('name="values[enable-keyboard]"', $html);
        $this->assertStringContainsString('name="values[access-mode]"', $html);
        $this->assertStringContainsString('name="values[direct-access-port]"', $html);
        $this->assertStringContainsString('name="values[proxy-password]"', $html);

        // A builtin row has no Include box and no value control.
        $builtin = $this->rowFor($html, 'hide-tray');
        $this->assertStringNotContainsString('name="include[]"', $builtin);
        $this->assertStringNotContainsString('name="values[hide-tray]"', $builtin);
        $this->assertStringContainsString('Custom-built client only', $builtin);

        // An "other" row says it cannot be set at all.
        $other = $this->rowFor($html, '2fa');
        $this->assertStringNotContainsString('name="include[]"', $other);
        $this->assertStringContainsString('Not settable', $other);
    }

    public function test_the_generated_posix_script_edits_the_users_file(): void
    {
        $missing = [];
        foreach (['sh', 'awk', 'mktemp'] as $binary) {
            $probe = new Process(['sh', '-c', 'command -v '.$binary]);
            $probe->run();
            if (! $probe->isSuccessful()) {
                $missing[] = $binary;
            }
        }
        if ($missing !== []) {
            $this->markTestSkipped('The POSIX merge script test needs '.implode(', ', $missing).'.');
        }

        $value = "x'y\"z\\w \$(id) `id` ; | & %PATH%";
        $output = (new ClientConfigBuilder)->build([
            'theme' => $value,
            'lang' => '',
        ], false);

        $posix = $this->block($output, 'linux', 'local')['body'];
        $directory = sys_get_temp_dir().'/rdapi-builder-'.bin2hex(random_bytes(6));
        $configDirectory = $directory.'/.config/rustdesk';
        $target = $configDirectory.'/RustDesk_local.toml';
        $sample = "id = '123456789'\n"
            ."theme_dark = 'unrelated'\n"
            ."[options]\n"
            ."theme = 'light'\n"
            ."lang = 'en'\n"
            ."version = '1.5.5'\n"
            ."[ui_flutter]\n"
            ."theme = 'dark'\n";

        mkdir($configDirectory, 0700, true);
        file_put_contents($target, $sample);
        $script = $directory.'/merge.sh';
        file_put_contents($script, $posix);

        try {
            $process = new Process(
                ['sh', $script],
                $directory,
                ['HOME' => $directory, 'XDG_CONFIG_HOME' => '', 'PATH' => '/usr/local/bin:/usr/bin:/bin'],
            );
            $process->run();

            $this->assertSame(0, $process->getExitCode(), 'The merge script failed: '.$process->getErrorOutput().$process->getOutput());
            $this->assertStringContainsString('Updated ', $process->getOutput());
            $this->assertStringContainsString('start RustDesk again', $process->getOutput());

            $merged = (string) file_get_contents($target);
            $lines = explode("\n", $merged);

            // Replaced: the old value is gone and the new line is a TOML basic string that
            // decodes back to the value the operator typed.
            $this->assertStringNotContainsString("theme = 'light'", $merged);
            $themeLine = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'theme = "')));
            $this->assertCount(1, $themeLine);
            $this->assertStringEndsWith('"', $themeLine[0]);
            $this->assertStringContainsString('\\"', $themeLine[0], 'The double quote in the value is escaped.');
            $this->assertStringContainsString('\\\\', $themeLine[0], 'The backslash in the value is escaped.');

            // Removed: the key the client should fall back on is cut out of [options].
            $this->assertStringNotContainsString('lang = ', $merged);

            // Untouched: the top-level keys and the following table keep their own value, and
            // the file keeps one [options] table only.
            $this->assertStringContainsString("id = '123456789'", $merged);
            $this->assertStringContainsString("theme_dark = 'unrelated'", $merged);
            $this->assertSame(1, substr_count($merged, '[options]'));
            $this->assertSame(1, substr_count($merged, "theme = 'dark'"));
            $this->assertStringContainsString("[ui_flutter]\ntheme = 'dark'", $merged);
            $this->assertStringNotContainsString("\n[ui_flutter]\n\n", $merged);

            // The new [options] entry sits inside [options], before [ui_flutter].
            $optionsStart = strpos($merged, '[options]');
            $this->assertGreaterThan((int) $optionsStart, strpos($merged, 'theme = "'));
            $this->assertLessThan(strpos($merged, '[ui_flutter]'), strpos($merged, 'theme = "'));

            // A backup was made, the file is private, and the temporary heredoc file is gone.
            $this->assertNotSame([], glob($target.'.bak-*') ?: []);
            $this->assertSame(0600, fileperms($target) & 0777);
        } finally {
            foreach (glob($directory.'/{,.}*', GLOB_BRACE) ?: [] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            foreach (glob($configDirectory.'/{,.}*', GLOB_BRACE) ?: [] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            @rmdir($configDirectory);
            @rmdir($directory.'/.config');
            @rmdir($directory);
        }
    }

    public function test_the_generated_windows_script_edits_the_users_file(): void
    {
        $pwsh = new Process(['sh', '-c', 'command -v pwsh']);
        $pwsh->run();
        if (! $pwsh->isSuccessful()) {
            $this->markTestSkipped('The PowerShell merge script test needs pwsh.');
        }

        $value = "x'y\"z\\w \$(id)";
        $output = (new ClientConfigBuilder)->build(['theme' => $value, 'lang' => ''], false);
        $script = $this->block($output, 'windows', 'local')['body'];

        $directory = sys_get_temp_dir().'/rdapi-builder-'.bin2hex(random_bytes(6));
        $configDirectory = $directory.'/RustDesk/config';
        $target = $configDirectory.'/RustDesk_local.toml';
        mkdir($configDirectory, 0700, true);
        file_put_contents($target, "id = '123456789'\n[options]\ntheme = 'light'\nlang = 'en'\n[ui_flutter]\ntheme = 'dark'\n");
        $scriptPath = $directory.'/merge.ps1';
        file_put_contents($scriptPath, $script);

        try {
            // The template builds the path from $env:APPDATA.
            $process = new Process(['pwsh', '-NoProfile', '-File', $scriptPath], $directory, [
                'APPDATA' => $directory,
                'PATH' => '/usr/local/bin:/usr/bin:/bin',
            ]);
            $process->run();

            $this->assertSame(0, $process->getExitCode(), 'The merge script failed: '.$process->getErrorOutput().$process->getOutput());

            $merged = (string) file_get_contents($target);
            $this->assertStringNotContainsString("theme = 'light'", $merged);
            $this->assertStringNotContainsString('lang = ', $merged);
            $this->assertStringContainsString("theme = 'dark'", $merged);
            $this->assertStringContainsString("[ui_flutter]\ntheme = 'dark'", str_replace(["\r\n", "\r"], "\n", $merged));
        } finally {
            foreach (glob($configDirectory.'/*') ?: [] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            foreach ([$scriptPath] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            @rmdir($configDirectory);
            @rmdir($directory.'/RustDesk');
            @rmdir($directory);
        }
    }

    public function test_the_generator_never_emits_a_key_with_no_route_even_when_called_directly(): void
    {
        // Defence in depth on top of the controller's own allow-list: the generator is also what
        // a future caller (a console command, an import) would use, so it refuses the same keys.
        $this->expectException(InvalidArgumentException::class);
        (new ClientConfigBuilder)->build(['hide-tray' => 'Y'], false);
    }
}
