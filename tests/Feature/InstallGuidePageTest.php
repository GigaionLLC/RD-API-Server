<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\Device;
use App\Models\User;
use App\Services\ClientConfigService;
use App\Support\ClientCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The signed-in install page (`/me/install`): the steps to put RustDesk on one machine and point
 * it at this server.
 *
 * The page is deliberately open to any signed-in account and deliberately carries no console
 * data, so these tests check four things: that the content is this server's own values (not the
 * public RustDesk network), that the operating system is detected and can be overridden, that the
 * download is only ever a link to the RustDesk project, and that nothing from the console leaks
 * into it.
 */
class InstallGuidePageTest extends TestCase
{
    use RefreshDatabase;

    /** One account per test: several tests sign in more than once. */
    private ?User $account = null;

    /**
     * A valid 32-byte server key — the public half a client verifies against. Generated here
     * rather than pasted, so no test fixture can be mistaken for a deployment's real key.
     */
    private static function serverKey(): string
    {
        return base64_encode(str_repeat('k', 32));
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'rustdesk.id_server' => 'rd.example.com:21116',
            'rustdesk.relay_server' => 'relay.example.com:21117',
            'rustdesk.api_server' => 'https://api.example.com',
            'rustdesk.key' => self::serverKey(),
        ]);
    }

    private function account(bool $admin = false, array $permissions = []): User
    {
        // Memoised: the username is unique, and several tests sign in more than once.
        if ($this->account !== null) {
            return $this->account;
        }

        $user = User::create([
            'username' => 'installer',
            'password' => 'secret12345',
            'is_admin' => $admin,
            'status' => User::STATUS_NORMAL,
        ]);

        if ($permissions !== []) {
            $role = AdminRole::create([
                'name' => 'Deploy viewer',
                'type' => AdminRole::TYPE_INDIVIDUAL,
                'scope' => [],
                'perms' => $permissions,
            ]);
            $user->adminRoles()->attach($role);
        }

        return $this->account = $user;
    }

    public function test_a_guest_is_sent_to_the_sign_in_page(): void
    {
        $this->get(route('me.install'))->assertRedirect(route('admin.login'));
    }

    public function test_any_signed_in_account_gets_the_steps_without_console_access(): void
    {
        $user = $this->account();

        $this->actingAs($user)
            ->get(route('me.install'))
            ->assertOk()
            ->assertSee('Connect a device to this server')
            ->assertSee('Install the RustDesk client')
            ->assertSee('Point it at this server')
            ->assertSee('rd.example.com')
            ->assertSee('relay.example.com')
            ->assertSee('https://api.example.com')
            ->assertSee('Settings → Network → ID/Relay Server');
    }

    public function test_the_page_explains_the_four_connection_values_in_plain_words(): void
    {
        $this->actingAs($this->account())
            ->get(route('me.install'))
            ->assertOk()
            ->assertSee('ID server')
            ->assertSee('Relay server')
            ->assertSee('Public key')
            ->assertSee('API server')
            ->assertSee('turns a RustDesk ID into a connection')
            ->assertSee('Carries the session when two peers cannot reach each other directly')
            ->assertSee('a look-alike server cannot impersonate it')
            ->assertSee('where clients sign in');
    }

    public function test_the_config_string_is_this_servers_own_and_decodes_like_the_client(): void
    {
        $html = $this->actingAs($this->account())->get(route('me.install'))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/id="installConfigString">(.*?)<\/textarea>/s', $html, $matches));
        $encoded = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);

        $decoded = json_decode(
            (string) base64_decode(strtr(strrev($encoded), '-_', '+/'), true),
            true,
        );

        $this->assertSame('rd.example.com', $decoded['host']);
        $this->assertSame('relay.example.com', $decoded['relay']);
        $this->assertSame('https://api.example.com', $decoded['api']);
        $this->assertSame(self::serverKey(), $decoded['key']);
    }

    public function test_the_command_line_form_reuses_the_service_quoting(): void
    {
        $html = $this->actingAs($this->account())
            ->get(route('me.install'))
            ->assertOk()
            // No User-Agent means the documented default system, Windows.
            ->assertSee('$env:ProgramFiles')
            ->assertDontSee('sudo rustdesk')
            ->getContent();

        // The binary path is the service's own table entry, escaped for the page as any value is.
        $expected = e(ClientConfigService::CLI_INVOCATIONS['Windows']['command'].' --config ');
        $this->assertStringContainsString($expected, $html);
    }

    public function test_the_operating_system_tab_overrides_the_detected_one(): void
    {
        $this->actingAs($this->account())
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)')
            ->get(route('me.install', ['os' => 'linux']))
            ->assertOk()
            ->assertSee('sudo rustdesk --config', false)
            ->assertSee(ClientConfigService::CLI_INVOCATIONS['Linux']['command'], false)
            ->assertDontSee('$env:ProgramFiles');
    }

    public function test_the_operating_system_is_detected_from_the_user_agent(): void
    {
        $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15';

        // An iPhone also says "Mac OS X"; the mobile tab must still win, and mobile offers the QR.
        $this->actingAs($this->account())
            ->withHeader('User-Agent', $iphone)
            ->get(route('me.install'))
            ->assertOk()
            ->assertSee('Scan the code below')
            ->assertSee('<svg', false)
            ->assertDontSee('Configuration string');

        // Android browsers say "Linux" too.
        $this->actingAs($this->account())
            ->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36')
            ->get(route('me.install'))
            ->assertOk()
            ->assertSee('Scan the code below')
            ->assertDontSee('Configuration string');

        $this->actingAs($this->account())
            ->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)')
            ->get(route('me.install'))
            ->assertOk()
            ->assertSee('/Applications/RustDesk.app/Contents/MacOS/rustdesk --config', false);
    }

    public function test_an_unknown_system_parameter_falls_back_to_detection(): void
    {
        $this->actingAs($this->account())
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)')
            ->get(route('me.install', ['os' => 'beos']))
            ->assertOk()
            ->assertSee('$env:ProgramFiles')
            ->assertDontSee('sudo rustdesk');
    }

    public function test_the_download_is_the_official_release_page_and_never_a_mirror(): void
    {
        $user = $this->account();

        $response = $this->actingAs($user)->get(route('me.install'))->assertOk();

        $response
            ->assertSee(ClientCompatibility::downloadUrl())
            ->assertSee(ClientCompatibility::releasesUrl())
            ->assertSee('RustDesk '.ClientCompatibility::RECOMMENDED_CLIENT_VERSION)
            // Nothing executable is ever served from this server: links only, no installer files.
            ->assertDontSee('.exe</a>', false)
            ->assertDontSee('.msi', false)
            ->assertDontSee('.dmg', false)
            ->assertDontSee('.deb', false);

        // The version the page recommends is the newest client docs/compatibility.md verifies.
        $doc = (string) file_get_contents(base_path('docs/compatibility.md'));
        $this->assertSame(1, preg_match('/^\*\*Compatibility:\*\* RustDesk client \d+\.\d+\.\d+ – (\d+\.\d+\.\d+)/mu', $doc, $m));
        $this->assertSame($m[1], ClientCompatibility::RECOMMENDED_CLIENT_VERSION);
    }

    public function test_the_page_is_never_cached_and_sends_no_referrer(): void
    {
        $this->actingAs($this->account())
            ->get(route('me.install'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_the_page_carries_no_console_data(): void
    {
        $user = $this->account();
        Device::create([
            'rustdesk_id' => 'secret-device-id',
            'uuid' => 'secret-device-uuid',
            'user_id' => $user->id,
        ]);

        $this->actingAs($user)
            ->get(route('me.install'))
            ->assertOk()
            ->assertDontSee('secret-device-id')
            ->assertDontSee('secret-device-uuid')
            ->assertDontSee('Dashboard')
            ->assertDontSee('Install tokens');
    }

    public function test_a_server_without_connection_details_says_so_instead_of_printing_an_empty_config(): void
    {
        config([
            'rustdesk.id_server' => '127.0.0.1:21116',
            'rustdesk.key' => '',
        ]);

        $this->actingAs($this->account())
            ->get(route('me.install'))
            ->assertOk()
            ->assertSee('This server has not published its connection details yet')
            ->assertDontSee('id="installConfigString"', false)
            ->assertDontSee('class="rd-config-qr__frame"', false);
    }
}
