<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The console's server-log viewer.
 *
 * Three properties are worth testing, and only one of them is cosmetic:
 *
 * 1. it shows the tail, grouped the way Laravel writes it, so a stack trace is one entry;
 * 2. credentials never reach the browser or the download — the log is behind a permission, but
 *    a token in a URL is still a token;
 * 3. `?file=` cannot read anything outside `storage/logs`, by traversal, by absolute path, or by
 *    symlink. That one is the reason this file exists at all.
 */
class AdminLogViewerTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach ($this->created as $path) {
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_it_shows_the_tail_grouped_into_entries(): void
    {
        $file = $this->logFile('viewer-basic', [
            '[2026-08-17 02:00:00] production.INFO: device 123456789 registered',
            '[2026-08-17 02:01:00] production.ERROR: heartbeat failed',
            '#0 /app/app/Http/Controllers/Api/SystemController.php(57): handle()',
            '#1 {main}',
            '[2026-08-17 02:02:00] production.WARNING: slow query',
        ]);

        $res = $this->actingAs($this->admin())->get(route('admin.logs.index', ['file' => $file]));

        $res->assertOk();
        $res->assertSee('heartbeat failed');
        $res->assertSee('slow query');
        // Newest first: the reason to open a log is what happened last.
        $this->assertLessThan(
            strpos($res->getContent(), 'registered'),
            strpos($res->getContent(), 'slow query'),
        );
        // A trace stays attached to its entry rather than arriving as two loose lines.
        $res->assertSee('2 more lines');
        $res->assertDontSee('#0 /app/app/Http/Controllers/Api/SystemController.php(57)', false);
    }

    public function test_log_text_is_escaped_rather_than_rendered(): void
    {
        $file = $this->logFile('viewer-escape', [
            '[2026-08-17 02:00:00] production.ERROR: <script>alert(1)</script> in a header',
        ]);

        $this->actingAs($this->admin())
            ->get(route('admin.logs.index', ['file' => $file]))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_credentials_are_masked_on_the_page_and_in_the_download(): void
    {
        $file = $this->logFile('viewer-secrets', [
            '[2026-08-17 02:00:00] production.ERROR: login failed for password=hunter2',
            '[2026-08-17 02:01:00] production.INFO: Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig',
            '[2026-08-17 02:02:00] production.INFO: GET https://hooks.example.test/hook?token=abc123&sign=deadbeef',
            '[2026-08-17 02:03:00] production.INFO: using key MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=',
            '[2026-08-17 02:04:00] production.WARNING: "api_key": "sk-live-1234567890"',
            '[2026-08-17 02:05:00] production.INFO: device 123456789 sent a heartbeat',
        ]);

        $admin = $this->admin();

        $page = $this->actingAs($admin)->get(route('admin.logs.index', ['file' => $file]))->assertOk();
        $download = $this->actingAs($admin)
            ->get(route('admin.logs.download', ['file' => $file]))
            ->assertOk();

        foreach ([$page->getContent(), $download->getContent()] as $body) {
            foreach (['hunter2', 'eyJhbGciOiJIUzI1NiJ9', 'abc123', 'deadbeef', 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=', 'sk-live-1234567890'] as $secret) {
                $this->assertStringNotContainsString($secret, $body, 'a credential survived redaction');
            }

            // The useful half survives: which endpoint, which device, which failure.
            $this->assertStringContainsString('hooks.example.test/hook', $body);
            $this->assertStringContainsString('device 123456789 sent a heartbeat', $body);
            // Masked, not removed: a reader can still see that a value was there. In the HTML
            // the marker is escaped, hence the bare word.
            $this->assertStringContainsString('redacted', $body);
        }
    }

    public function test_the_level_filter_narrows_the_entries(): void
    {
        $file = $this->logFile('viewer-levels', [
            '[2026-08-17 02:00:00] production.INFO: an informational line',
            '[2026-08-17 02:01:00] production.ERROR: a failing line',
        ]);

        $res = $this->actingAs($this->admin())
            ->get(route('admin.logs.index', ['file' => $file, 'level' => 'error']))
            ->assertOk();

        $res->assertSee('a failing line');
        $res->assertDontSee('an informational line');
    }

    public function test_the_line_count_limits_how_far_back_it_reads(): void
    {
        // More lines than the smallest option offers, so the trim is observable.
        $lines = [];
        for ($i = 0; $i < 120; $i++) {
            $lines[] = sprintf('[2026-08-17 02:%02d:00] production.INFO: line %d', $i % 60, $i);
        }
        $file = $this->logFile('viewer-lines', $lines);

        $res = $this->actingAs($this->admin())
            ->get(route('admin.logs.index', ['file' => $file, 'lines' => 100]))
            ->assertOk();

        $res->assertSee('line 119');
        $res->assertDontSee('line 0');
    }

    public function test_the_download_is_a_plain_text_attachment_that_is_never_cached(): void
    {
        $file = $this->logFile('viewer-download', ['[2026-08-17 02:00:00] production.ERROR: boom']);

        $res = $this->actingAs($this->admin())
            ->get(route('admin.logs.download', ['file' => $file]))
            ->assertOk();

        $this->assertStringContainsString('text/plain', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment;', (string) $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        // Chronological in the file, oldest first, whatever the page shows.
        $this->assertStringContainsString('[2026-08-17 02:00:00] production.ERROR: boom', (string) $res->getContent());
    }

    /**
     * The security test: a name that is not a plain file in the log directory must 404 without
     * revealing whether the path exists.
     */
    public function test_a_file_parameter_cannot_escape_the_log_directory(): void
    {
        $this->logFile('viewer-legit', ['[2026-08-17 02:00:00] production.INFO: harmless']);

        $outside = base_path('.env');
        $link = storage_path('logs/viewer-link.log');
        @unlink($link);
        if (@symlink($outside, $link) === false) {
            $this->markTestSkipped('symlinks are not available in this environment');
        }
        $this->created[] = $link;

        $attempts = [
            '../../.env',
            '..%2F..%2F.env',
            '....//....//.env',
            '/etc/passwd',
            $outside,
            'viewer-legit.log/../../.env',
            '.env',
            'laravel.php',
            'viewer-link.log',       // a symlink, even one that resolves to a real file
            'logs/viewer-legit.log', // nested path
            str_repeat('a', 200).'.log',
        ];

        $admin = $this->admin();

        foreach ($attempts as $attempt) {
            $this->actingAs($admin)
                ->get(route('admin.logs.index', ['file' => $attempt]))
                ->assertNotFound();

            $this->actingAs($admin)
                ->get(route('admin.logs.download', ['file' => $attempt]))
                ->assertNotFound();
        }
    }

    public function test_unknown_level_and_line_values_fall_back_to_defaults(): void
    {
        $file = $this->logFile('viewer-fallback', ['[2026-08-17 02:00:00] production.ERROR: still visible']);

        $this->actingAs($this->admin())
            ->get(route('admin.logs.index', ['file' => $file, 'level' => 'verbose', 'lines' => 999999]))
            ->assertOk()
            ->assertSee('still visible');
    }

    public function test_an_empty_log_directory_says_so_instead_of_failing(): void
    {
        // Nothing to resolve: the page has to render, not 404.
        File::ensureDirectoryExists(storage_path('logs'));

        $res = $this->actingAs($this->admin())->get(route('admin.logs.index', ['file' => '']));
        $res->assertOk();
    }

    public function test_a_signed_out_visitor_is_sent_to_the_login_page(): void
    {
        $stranger = User::create(['username' => 'log-stranger', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);
        $stranger->is_admin = false;
        $stranger->save();

        $this->actingAs($stranger)->get(route('admin.logs.index'))->assertRedirect(route('admin.login'));
        $this->actingAs($stranger)->get(route('admin.logs.download'))->assertRedirect(route('admin.login'));
    }

    public function test_a_delegate_without_the_settings_permission_is_refused(): void
    {
        $group = Group::create(['name' => 'Log readers', 'type' => Group::TYPE_DEFAULT]);
        $role = AdminRole::create([
            'name' => 'No logs',
            'type' => AdminRole::TYPE_GROUP,
            'scope' => [$group->id],
            'perms' => ['devices.view'],
        ]);
        $delegate = User::create([
            'username' => 'log-delegate',
            'password' => 'secret12345',
            'is_admin' => false,
            'status' => User::STATUS_NORMAL,
            'group_id' => $group->id,
        ]);
        $delegate->adminRoles()->attach($role);

        $this->actingAs($delegate)->getJson(route('admin.logs.index'))->assertForbidden();
        $this->actingAs($delegate)->getJson(route('admin.logs.download'))->assertForbidden();
    }

    public function test_the_sidebar_links_to_it(): void
    {
        $this->actingAs($this->admin())
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Server logs');
    }

    /**
     * Write a fixture log file into storage/logs and return its name.
     *
     * @param  list<string>  $lines
     */
    private function logFile(string $name, array $lines): string
    {
        File::ensureDirectoryExists(storage_path('logs'));

        $file = $name.'-'.substr(uniqid('', true), -6).'.log';
        $path = storage_path('logs/'.$file);
        file_put_contents($path, implode("\n", $lines)."\n");
        $this->created[] = $path;

        return $file;
    }

    private function admin(): User
    {
        $user = User::create(['username' => 'log-admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);
        $user->is_admin = true;
        $user->save();

        return $user;
    }
}
