<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\User;
use App\Services\ClientConfigBuilder;
use App\Support\RustDeskTomlOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Phase 3 compare step of the builder: paste a client config file, see what the generated
 * output would change in it.
 *
 * The paste is untrusted text from a POST body. These tests pin the four properties that matter:
 * a diff is classified per selected key of the file's own tier; a secret is only ever reported as
 * set or not set; nothing else of the paste survives into the page or the session; and the POST
 * keeps the authorization and the no-store headers it had before the compare step existed.
 */
class ClientConfigCompareTest extends TestCase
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
            // One name per permission set: two delegates in one test may not share a name.
            'name' => 'Delegate '.substr(sha1($cacheKey), 0, 8),
            'type' => AdminRole::TYPE_INDIVIDUAL,
            'scope' => [],
            'perms' => $perms,
        ]);
        $user = User::create([
            // One username per permission set: two delegates in one test are two accounts.
            'username' => 'delegate-'.substr(sha1($cacheKey), 0, 8),
            'password' => 'secret12345', 'is_admin' => false, 'status' => User::STATUS_NORMAL,
        ]);
        $user->adminRoles()->attach($role);

        return $this->delegateUsers[$cacheKey] = $user;
    }

    /**
     * The `<tr>` of one key in the diff table.
     */
    private function diffRow(string $html, string $key): string
    {
        $start = strpos($html, 'data-diff-row data-key="'.e($key).'"');
        $this->assertNotFalse($start, "The diff has no row for {$key}.");

        return substr($html, (int) $start, (int) strpos($html, '</tr>', (int) $start) - (int) $start);
    }

    /**
     * Only the comparison section, so an assertion cannot be satisfied by the generated output.
     */
    private function comparisonSection(string $html): string
    {
        $start = strpos($html, 'id="builder-comparison"');
        $this->assertNotFalse($start, 'The response has no comparison section.');
        $end = strpos($html, 'id="option-legend-title"', (int) $start);
        $this->assertNotFalse($end, 'The comparison section has no end marker.');

        return substr($html, (int) $start, (int) $end - (int) $start);
    }

    public function test_the_diff_table_covers_the_selected_keys_of_the_pasted_files_tier(): void
    {
        $response = $this->actingAs($this->delegate(['deploy.view']))
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard', 'whitelist', 'theme'],
                'values' => [
                    'enable-keyboard' => 'Y',
                    'whitelist' => '10.0.0.1',
                    'theme' => 'dark',
                ],
                'current_config_file' => 'settings',
                'current_config' => "[options]\nenable-keyboard = 'N'\ntheme = 'light'\n",
            ])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('Expires', '0')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('What this would change in RustDesk2.toml');

        $html = (string) $response->getContent();

        // Only the settings keys are diffed against RustDesk2.toml; theme lives in another file.
        $this->assertStringContainsString('data-diff-row data-key="enable-keyboard"', $html);
        $this->assertStringContainsString('data-diff-row data-key="whitelist"', $html);
        $this->assertStringNotContainsString('data-diff-row data-key="theme"', $html);
        // The theme row still exists in the catalog table, so the key itself is on the page.
        $this->assertStringContainsString('name="values[theme]"', $html);
    }

    public function test_every_change_is_classified(): void
    {
        $response = $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => [
                    'whitelist',
                    'enable-keyboard',
                    'custom-rendezvous-server',
                    'direct-access-port',
                    'enable-clipboard',
                ],
                'values' => [
                    'whitelist' => '10.0.0.1',            // absent in the file, set here      -> add
                    'enable-keyboard' => 'Y',             // 'N' in the file                   -> change
                    'custom-rendezvous-server' => '',     // 'rd.example.com' in the file       -> remove
                    'direct-access-port' => '21118',      // the same value in the file         -> unchanged
                    'enable-clipboard' => '',             // absent, and left empty             -> not set
                ],
                'current_config_file' => 'settings',
                'current_config' => <<<'TOML'
                    [options]
                    enable-keyboard = 'N'
                    custom-rendezvous-server = 'rd.example.com'
                    direct-access-port = '21118'
                    TOML,
            ])
            ->assertOk();

        $html = (string) $response->getContent();

        $expected = [
            'whitelist' => 'add',
            'enable-keyboard' => 'change',
            'custom-rendezvous-server' => 'remove',
            'direct-access-port' => 'unchanged',
            'enable-clipboard' => 'not set',
        ];
        foreach ($expected as $key => $change) {
            $row = $this->diffRow($html, $key);
            $this->assertStringContainsString('>'.$change.'</span>', $row, "The {$key} row is not a {$change}.");
        }

        // The current and new value columns say what each change means.
        $this->assertStringContainsString('<code class="rd-code">10.0.0.1</code>', $this->diffRow($html, 'whitelist'));
        $this->assertStringContainsString('>'.ClientConfigBuilder::ABSENT_VALUE.'</code>', $this->diffRow($html, 'whitelist'));
        $this->assertStringContainsString('<code class="rd-code">N</code>', $this->diffRow($html, 'enable-keyboard'));
        $this->assertStringContainsString('<code class="rd-code">'.ClientConfigBuilder::EMPTY_VALUE.'</code>', $this->diffRow($html, 'enable-clipboard'));
        $this->assertStringContainsString('<code class="rd-code">21118</code>', $this->diffRow($html, 'direct-access-port'));
    }

    public function test_a_secret_value_is_never_shown_only_whether_it_is_set(): void
    {
        $pastedSecret = 'seeded-proxy-secret';
        $typedSecret = 'typed-proxy-secret';

        $html = (string) $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['proxy-password'],
                'values' => ['proxy-password' => $typedSecret],
                'current_config_file' => 'settings',
                'current_config' => "[options]\nproxy-password = '{$pastedSecret}'\n",
            ])
            ->assertOk()
            ->getContent();

        $section = $this->comparisonSection($html);
        $row = $this->diffRow($section, 'proxy-password');

        $this->assertStringContainsString(ClientConfigBuilder::MASKED_SET, $row);
        $this->assertStringContainsString('>change</span>', $row);
        // Neither secret is anywhere in the comparison: not the pasted one, not the typed one.
        $this->assertStringNotContainsString($pastedSecret, $section);
        $this->assertStringNotContainsString($typedSecret, $section);
        $this->assertStringNotContainsString($pastedSecret, $html);
    }

    public function test_a_secret_key_the_pasted_file_does_not_carry_is_reported_as_not_set(): void
    {
        $html = (string) $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['proxy-password'],
                'values' => ['proxy-password' => 'typed-proxy-secret'],
                'current_config_file' => 'settings',
                'current_config' => "[options]\nenable-keyboard = 'Y'\n",
            ])
            ->assertOk()
            ->getContent();

        $row = $this->diffRow($this->comparisonSection($html), 'proxy-password');

        $this->assertStringContainsString(ClientConfigBuilder::MASKED_UNSET, $row);
        $this->assertStringContainsString(ClientConfigBuilder::MASKED_SET, $row, 'The new value is set, so the row says so.');
        $this->assertStringContainsString('>add</span>', $row);
    }

    public function test_the_paste_appears_only_as_the_diffed_values_of_normal_keys(): void
    {
        $response = $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['whitelist'],
                'values' => ['whitelist' => '10.0.0.1'],
                'current_config_file' => 'settings',
                'current_config' => "# paste-comment-marker\n"
                    ."[options]\n"
                    ."whitelist = 'panel-marker-1'\n"
                    ."preset-address-book-note = 'unselected-value-marker'\n"
                    ."theme = 'foreign-value-marker'\n"
                    ."this line is not a pair (unparsed-marker)\n"
                    ."unknown-key-here = 'unknown-value-marker'\n"
                    ."[ui_flutter]\n"
                    ."theme = 'outside-table-marker'\n",
            ])
            ->assertOk();

        $html = (string) $response->getContent();
        $section = $this->comparisonSection($html);

        // The one value the operator selected is the only one of the paste that is shown.
        $this->assertStringContainsString('panel-marker-1', $section);

        foreach ([
            'paste-comment-marker',            // a comment
            'unselected-value-marker',         // a key the operator did not select
            'foreign-value-marker',            // a key of another tier
            'outside-table-marker',            // another table
            'unparsed-marker',                 // a line the reader skipped
            'unknown-value-marker',            // a key the catalog does not know
        ] as $marker) {
            $this->assertStringNotContainsString($marker, $html, "The pasted text leaked: {$marker}");
        }

        // The textarea comes back empty, so a second generate never resubmits the paste.
        $this->assertMatchesRegularExpression('/<textarea[^>]*name="current_config"[^>]*><\/textarea>/', $html);
    }

    public function test_an_unknown_key_is_listed_by_name_and_a_name_that_is_not_a_key_is_only_counted(): void
    {
        $html = (string) $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => ['enable-keyboard' => 'Y'],
                'current_config_file' => 'settings',
                'current_config' => "[options]\n"
                    ."not-a-catalog-key = 'x'\n"
                    ."\"<script>alert(1)</script>\" = 'y'\n",
            ])
            ->assertOk()
            ->getContent();

        $section = $this->comparisonSection($html);

        $this->assertStringContainsString('<code class="rd-code">not-a-catalog-key</code>', $section);
        $this->assertStringContainsString('1 further name is not shown', $section);
        // The name that is not shaped like an option key is counted, never rendered.
        $this->assertStringNotContainsString('alert(1)', $section);
        $this->assertStringNotContainsString('&lt;script&gt;', $section);
    }

    public function test_a_key_of_another_tier_is_named_with_the_file_it_lives_in(): void
    {
        $section = $this->comparisonSection((string) $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => ['enable-keyboard' => 'Y'],
                'current_config_file' => 'settings',
                'current_config' => "[options]\ntheme = 'dark'\nview_only = 'Y'\n2fa = 'Y'\n",
            ])
            ->assertOk()
            ->getContent());

        $this->assertStringContainsString('<code class="rd-code">theme</code> lives in RustDesk_local.toml, has no effect here.', $section);
        $this->assertStringContainsString('<code class="rd-code">view_only</code> lives in RustDesk_default.toml, has no effect here.', $section);
        // A key in no 1.5.5 list names the fact instead of a file it does not have.
        $this->assertStringContainsString('<code class="rd-code">2fa</code> lives in no RustDesk 1.5.5 key list, has no effect here.', $section);
        $this->assertStringNotContainsString('dark', $section);
    }

    public function test_the_unreadable_line_count_is_reported_without_the_lines(): void
    {
        $section = $this->comparisonSection((string) $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => ['enable-keyboard' => 'Y'],
                'current_config_file' => 'settings',
                'current_config' => "[options]\ntheme = 42\nkey = bare\nenable-keyboard = 'Y'\n",
            ])
            ->assertOk()
            ->getContent());

        $this->assertStringContainsString('2 lines inside <code class="rd-code">[options]</code> could not be read', $section);
        $this->assertStringNotContainsString('bare', $section);
    }

    public function test_a_local_file_is_compared_against_the_local_tier(): void
    {
        $html = (string) $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['theme', 'enable-keyboard'],
                'values' => ['theme' => 'dark', 'enable-keyboard' => 'Y'],
                'current_config_file' => 'local',
                'current_config' => "[options]\ntheme = 'light'\nenable-keyboard = 'N'\n",
            ])
            ->assertOk()
            ->getContent();

        $section = $this->comparisonSection($html);

        $this->assertStringContainsString('What this would change in RustDesk_local.toml', $section);
        $this->assertStringContainsString('data-diff-row data-key="theme"', $section);
        $this->assertStringNotContainsString('data-diff-row data-key="enable-keyboard"', $section);
        // enable-keyboard is a settings key pasted into a per-user file: it has no effect there.
        $this->assertStringContainsString('<code class="rd-code">enable-keyboard</code> lives in RustDesk2.toml, has no effect here.', $section);
        // The form keeps the file the operator compared against.
        $this->assertMatchesRegularExpression('/<option value="local" selected>/', $html);
    }

    public function test_a_build_without_a_paste_has_no_comparison(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => ['enable-keyboard' => 'Y'],
            ])
            ->assertOk()
            ->assertDontSee('id="builder-comparison"', false)
            ->assertDontSee('What this would change in');
    }

    public function test_a_file_that_looks_like_rustdesk_toml_is_refused_and_never_flashed(): void
    {
        $marker = '424242424';

        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => ['enable-keyboard' => 'Y'],
                'current_config_file' => 'settings',
                'current_config' => "id = '{$marker}'\n[options]\nenable-keyboard = 'N'\n",
            ])
            ->assertRedirect(route('admin.client-config.options'))
            ->assertSessionHasErrors(['current_config' => RustDeskTomlOptions::SECRET_FILE_MESSAGE])
            ->assertSessionMissing('_old_input.current_config');

        $this->assertStringNotContainsString($marker, serialize(session()->all()));
        // Only the file it was meant for comes back, so the operator can try again.
        $this->assertSame('settings', session('_old_input.current_config_file'));
    }

    public function test_the_size_line_and_control_character_limits_are_enforced(): void
    {
        $cases = [
            str_repeat('a', RustDeskTomlOptions::MAX_BYTES + 1) => RustDeskTomlOptions::TOO_LARGE_MESSAGE,
            str_repeat("a\n", RustDeskTomlOptions::MAX_LINES + 1) => RustDeskTomlOptions::TOO_MANY_LINES_MESSAGE,
            "[options]\ntheme = \"a\x00b\"\n" => RustDeskTomlOptions::CONTROL_CHARACTER_MESSAGE,
        ];

        foreach ($cases as $pasted => $message) {
            $this->actingAs($this->admin())
                ->post(route('admin.client-config.build'), [
                    'include' => ['enable-keyboard'],
                    'values' => ['enable-keyboard' => 'Y'],
                    'current_config_file' => 'settings',
                    'current_config' => $pasted,
                ])
                ->assertRedirect(route('admin.client-config.options'))
                ->assertSessionHasErrors(['current_config' => $message])
                ->assertSessionMissing('_old_input.current_config');
        }
    }

    public function test_a_paste_without_a_file_choice_is_refused(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => ['enable-keyboard' => 'Y'],
                'current_config' => "[options]\nenable-keyboard = 'N'\n",
            ])
            ->assertRedirect(route('admin.client-config.options'))
            ->assertSessionHasErrors(['current_config' => 'Choose which file you pasted, so the comparison knows where its keys live.'])
            ->assertSessionMissing('_old_input.current_config');

        // A file the builder does not offer is refused too, whatever the paste is.
        $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => ['enable-keyboard' => 'Y'],
                'current_config_file' => 'builtin',
                'current_config' => "[options]\nenable-keyboard = 'N'\n",
            ])
            ->assertRedirect(route('admin.client-config.options'))
            ->assertSessionHasErrors([
                'current_config_file' => 'Choose RustDesk2.toml, RustDesk_local.toml or RustDesk_default.toml.',
            ]);
    }

    public function test_a_pasted_value_is_escaped_in_the_diff(): void
    {
        $html = (string) $this->actingAs($this->admin())
            ->post(route('admin.client-config.build'), [
                'include' => ['whitelist'],
                'values' => ['whitelist' => '10.0.0.1'],
                'current_config_file' => 'settings',
                'current_config' => "[options]\nwhitelist = '<script>alert(1)</script>'\n",
            ])
            ->assertOk()
            ->getContent();

        $section = $this->comparisonSection($html);

        $this->assertStringNotContainsString('<script>alert(1)</script>', $section);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $section);
    }

    public function test_a_holder_of_deploy_view_gets_the_diff_with_no_store_headers(): void
    {
        $this->actingAs($this->delegate(['deploy.view']))
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => ['enable-keyboard' => 'Y'],
                'current_config_file' => 'settings',
                'current_config' => "[options]\nenable-keyboard = 'N'\n",
            ])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('What this would change in RustDesk2.toml');
    }

    public function test_a_user_without_deploy_view_cannot_compare(): void
    {
        $this->actingAs($this->delegate(['devices.view']))
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => ['enable-keyboard' => 'Y'],
                'current_config_file' => 'settings',
                'current_config' => "[options]\nenable-keyboard = 'N'\n",
            ])
            ->assertForbidden();
    }

    public function test_a_guest_is_redirected_to_the_console_login(): void
    {
        $this->post(route('admin.client-config.build'), [
            'current_config_file' => 'settings',
            'current_config' => "[options]\nenable-keyboard = 'N'\n",
        ])->assertRedirect('/admin/login');
    }

    public function test_the_form_offers_the_compare_step_closed_with_its_own_help(): void
    {
        $html = (string) $this->actingAs($this->admin())
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('<details class="rd-card rd-card--quiet rd-compare" id="builderCompare" >', $html);
        $this->assertStringContainsString('Compare with a client\'s current config', $html);
        $this->assertStringContainsString('value="settings"', $html);
        $this->assertStringContainsString('RustDesk2.toml — device settings', $html);
        $this->assertStringContainsString('value="local"', $html);
        $this->assertStringContainsString('RustDesk_local.toml — this user', $html);
        $this->assertStringContainsString('value="display"', $html);
        // Blade escapes the apostrophe in the label.
        $this->assertStringContainsString('RustDesk_default.toml — this user&#039;s defaults', $html);
        $this->assertStringContainsString('name="current_config"', $html);
        $this->assertStringContainsString(
            "Paste the file's contents. Never paste RustDesk.toml: it holds the device ID, password and keys.",
            $html,
        );
        // Closed by default: opening it is the operator's choice, and it needs no JavaScript.
        $this->assertStringNotContainsString('id="builderCompare" open', $html);
    }

    public function test_the_compare_step_reopens_after_a_rejected_paste(): void
    {
        $html = (string) $this->actingAs($this->admin())
            ->followingRedirects()
            ->post(route('admin.client-config.build'), [
                'include' => ['enable-keyboard'],
                'values' => ['enable-keyboard' => 'Y'],
                'current_config_file' => 'settings',
                'current_config' => "id = '424242424'\n",
            ])
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/id="builderCompare"\s+open/', $html);
        $this->assertStringContainsString(RustDeskTomlOptions::SECRET_FILE_MESSAGE, $html);
        // The rejected paste is not in the textarea, and only its message is on the page.
        $this->assertStringNotContainsString('424242424', $html);
    }
}
