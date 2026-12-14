<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\InstallShareEvent;
use App\Models\InstallShareLink;
use App\Models\User;
use App\Services\InstallShareService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Public install links (`/s/<token>`): the address an administrator hands to someone who has no
 * account here.
 *
 * The properties worth failing a build over are all here: the token is never stored in a readable
 * form and is shown once, a link stops working at its deadline / view ceiling / revocation, every
 * refusal is one indistinguishable 404, the page carries no console data and is not indexable or
 * cacheable, the server-wide switch is authoritative, and each create/view/revoke is audited.
 */
class InstallShareLinkTest extends TestCase
{
    use RefreshDatabase;

    /** One administrator per test: `admin()` is called from both the test and its helpers. */
    private ?User $adminUser = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'rustdesk.id_server' => 'rd.example.com:21116',
            'rustdesk.relay_server' => 'relay.example.com:21117',
            'rustdesk.api_server' => 'https://api.example.com',
            'rustdesk.key' => base64_encode(str_repeat('s', 32)),
        ]);
    }

    private function admin(): User
    {
        return $this->adminUser ??= User::create([
            'username' => 'share-admin',
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);
    }

    private function shares(): InstallShareService
    {
        return app(InstallShareService::class);
    }

    private function enable(): void
    {
        $this->shares()->setEnabled(true);
    }

    /**
     * Issue a link through the service, exactly as the console's create form ends up doing.
     *
     * @param  array{label?: string|null, max_views?: int|null, expires_at?: Carbon}  $overrides
     * @return array{link: InstallShareLink, token: string}
     */
    private function issue(array $overrides = []): array
    {
        $issued = $this->shares()->issue(
            $this->admin(),
            [
                'label' => $overrides['label'] ?? null,
                'expires_at' => $overrides['expires_at'] ?? now()->addDay(),
                'max_views' => $overrides['max_views'] ?? null,
            ],
            '10.0.0.1',
        );

        return $issued;
    }

    private function publicUrl(string $token): string
    {
        return route('install-share.show', ['token' => $token]);
    }

    public function test_creating_a_link_shows_the_address_once_and_stores_only_its_digest(): void
    {
        $this->enable();

        $response = $this->actingAs($this->admin())->post(route('admin.install-shares.store'), [
            'label' => 'Berlin rollout',
            'lifetime' => '1d',
            'max_views' => 5,
        ]);

        $response->assertRedirect(route('admin.install-shares.index'))
            ->assertSessionHas('status')
            ->assertSessionHas('install_share_url');

        $url = (string) session('install_share_url');
        $token = basename((string) parse_url($url, PHP_URL_PATH));

        // 32 random bytes, rendered as hex: long enough that guessing is not a threat model.
        $this->assertSame(64, strlen($token));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $this->assertSame($url, $this->publicUrl($token));

        $row = (array) DB::table('install_share_links')->first();
        $this->assertSame(hash('sha256', $token), $row['token_hash']);
        $this->assertStringNotContainsString($token, implode('|', array_map('strval', $row)));

        // Shown once: the redirect target carries it, the page after that does not.
        $this->actingAs($this->admin())
            ->get(route('admin.install-shares.index'))
            ->assertOk()
            ->assertSee($token);

        $this->actingAs($this->admin())
            ->get(route('admin.install-shares.index'))
            ->assertOk()
            ->assertDontSee($token);
    }

    public function test_the_public_page_shows_the_install_content_without_any_console_data(): void
    {
        $this->enable();
        $admin = $this->admin();
        Device::create([
            'rustdesk_id' => 'internal-device-id',
            'uuid' => 'internal-device-uuid',
            'user_id' => $admin->id,
        ]);

        $issued = $this->shares()->issue(
            $admin,
            ['label' => 'INTERNAL-LABEL-XYZ', 'expires_at' => now()->addHour(), 'max_views' => null],
            '10.0.0.1',
        );

        $response = $this->get($this->publicUrl($issued['token']));

        $response->assertOk()
            // The same install content the signed-in page shows…
            ->assertSee('Install the RustDesk client')
            ->assertSee('Point it at this server')
            ->assertSee('rd.example.com')
            ->assertSee('id="installConfigString"', false)
            // …and nothing that belongs to the console.
            ->assertDontSee('INTERNAL-LABEL-XYZ')
            ->assertDontSee('share-admin')
            ->assertDontSee('internal-device-id')
            ->assertDontSee('internal-device-uuid')
            ->assertDontSee('Install links')
            ->assertDontSee('Dashboard')
            ->assertSee('name="robots" content="noindex, nofollow"', false);

        $response->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_an_unknown_token_is_a_generic_404_that_is_not_cached(): void
    {
        $this->enable();

        $this->get($this->publicUrl(str_repeat('a', 64)))
            ->assertNotFound()
            ->assertDontSee('rd.example.com')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_expiry_revocation_and_exhaustion_all_answer_the_same_404(): void
    {
        $this->enable();

        $expired = $this->issue(['expires_at' => now()->addHour()]);
        $revoked = $this->issue();
        $this->shares()->revoke($this->admin(), $revoked['link']);
        $exhausted = $this->issue(['max_views' => 1]);

        // Use up the third link's single view.
        $this->get($this->publicUrl($exhausted['token']))->assertOk();

        $this->travel(2)->hours();

        $unknown = $this->get($this->publicUrl(str_repeat('b', 64)));
        $unknown->assertNotFound();

        foreach ([$expired['token'], $revoked['token'], $exhausted['token']] as $token) {
            $response = $this->get($this->publicUrl($token));

            $response->assertNotFound()->assertDontSee('rd.example.com');
            $this->assertSame(
                $unknown->getContent(),
                $response->getContent(),
                'Every unusable token must be indistinguishable from an unknown one.',
            );
        }
    }

    public function test_the_view_ceiling_is_enforced_and_counted_atomically(): void
    {
        $this->enable();
        $issued = $this->issue(['max_views' => 2]);

        $this->get($this->publicUrl($issued['token']))->assertOk();
        $this->get($this->publicUrl($issued['token']))->assertOk();
        $this->get($this->publicUrl($issued['token']))->assertNotFound();

        $link = $issued['link']->fresh();
        $this->assertSame(2, $link->views);
        $this->assertNotNull($link->last_viewed_at);
        $this->assertTrue($link->isExhausted());
    }

    public function test_parallel_claims_of_the_last_view_cannot_both_succeed(): void
    {
        $this->enable();
        $issued = $this->issue(['max_views' => 1]);

        $first = $this->shares()->claimView($issued['token'], '10.0.0.2');
        $second = $this->shares()->claimView($issued['token'], '10.0.0.3');

        $this->assertNotNull($first);
        $this->assertNull($second, 'Two readers must not both claim the last allowed view.');
        $this->assertSame(1, $issued['link']->fresh()->views);
    }

    public function test_revoking_twice_records_one_revocation(): void
    {
        $this->enable();
        $issued = $this->issue();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->delete(route('admin.install-shares.revoke', $issued['link']))
            ->assertRedirect(route('admin.install-shares.index'));

        $this->actingAs($admin)
            ->delete(route('admin.install-shares.revoke', $issued['link']->fresh()))
            ->assertRedirect(route('admin.install-shares.index'));

        $this->assertNotNull($issued['link']->fresh()->revoked_at);
        $this->assertSame(
            1,
            InstallShareEvent::query()->where('event', InstallShareEvent::REVOKED)->count(),
        );
    }

    public function test_the_server_wide_switch_defaults_to_off_and_gates_every_link(): void
    {
        // Default: no setting row, so nothing opens and nothing can be created.
        $this->assertFalse($this->shares()->enabled());

        $issued = $this->issue();
        $this->get($this->publicUrl($issued['token']))->assertNotFound();

        $this->actingAs($this->admin())
            ->from(route('admin.install-shares.index'))
            ->post(route('admin.install-shares.store'), ['lifetime' => '1d'])
            ->assertRedirect(route('admin.install-shares.index'))
            ->assertSessionHasErrors('enabled');

        // Only the link issued directly through the service exists: the form refused to add one.
        $this->assertSame(1, InstallShareLink::query()->count());
        $this->assertSame($issued['link']->id, InstallShareLink::query()->sole()->id);

        // Turning it on opens the existing link…
        $this->actingAs($this->admin())
            ->put(route('admin.install-shares.setting'), ['enabled' => '1'])
            ->assertRedirect(route('admin.install-shares.index'));

        $this->assertTrue($this->shares()->enabled());
        $this->get($this->publicUrl($issued['token']))->assertOk();

        // …and turning it off closes it again, without touching the row.
        $this->actingAs($this->admin())
            ->put(route('admin.install-shares.setting'), ['enabled' => '0'])
            ->assertRedirect(route('admin.install-shares.index'));

        $this->get($this->publicUrl($issued['token']))->assertNotFound();
        $this->assertNull($issued['link']->fresh()->revoked_at);
    }

    public function test_the_public_page_is_rate_limited_per_address(): void
    {
        $this->enable();
        $issued = $this->issue();

        $url = $this->publicUrl($issued['token']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);

        for ($i = 0; $i < 30; $i++) {
            $this->get($url)->assertOk();
        }

        // The 31st request from the same address is refused before the token is even examined.
        $this->get($url)->assertStatus(429);

        // A different address keeps its own budget, so one noisy host cannot lock everyone out.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8']);
        $this->get($url)->assertOk();
    }

    public function test_create_view_and_revoke_are_audited(): void
    {
        $this->enable();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.install-shares.store'), [
            'label' => 'Audit me',
            'lifetime' => '6h',
        ])->assertRedirect(route('admin.install-shares.index'));

        $token = basename((string) parse_url((string) session('install_share_url'), PHP_URL_PATH));
        $link = InstallShareLink::query()->firstOrFail();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9']);
        $this->get($this->publicUrl($token))->assertOk();

        $created = InstallShareEvent::query()->where('event', InstallShareEvent::CREATED)->sole();
        $this->assertSame($admin->id, $created->user_id);

        $viewed = InstallShareEvent::query()->where('event', InstallShareEvent::VIEWED)->sole();
        $this->assertNull($viewed->user_id, 'A share link exists for people who have no account here.');
        $this->assertSame('198.51.100.9', $viewed->ip);
        $this->assertSame($link->id, $viewed->install_share_link_id);

        $this->actingAs($admin)->delete(route('admin.install-shares.revoke', $link));
        $this->assertSame(1, InstallShareEvent::query()->where('event', InstallShareEvent::REVOKED)->count());
    }

    public function test_expiry_presets_and_the_exact_date_are_bounded(): void
    {
        $this->enable();

        $this->travelTo(Carbon::parse('2026-03-04 10:00:00'));

        $this->assertSame(
            '2026-03-04 11:00:00',
            InstallShareService::expiryForPreset('1h')?->toDateTimeString(),
        );
        $this->assertSame(
            '2026-04-03 10:00:00',
            InstallShareService::expiryForPreset('30d')?->toDateTimeString(),
        );
        $this->assertNull(InstallShareService::expiryForPreset('nonsense'));

        // "Expires on the 5th" stays usable through the 5th.
        $this->assertSame(
            '2026-03-05 23:59:59',
            InstallShareService::expiryForDate('2026-03-05')?->toDateTimeString(),
        );
    }

    public function test_the_create_form_rejects_a_date_beyond_the_limit_and_a_zero_view_cap(): void
    {
        $this->enable();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.install-shares.store'), [
                'lifetime' => 'date',
                'expires_on' => now()->addDays(400)->toDateString(),
            ])
            ->assertSessionHasErrors('expires_on');

        $this->actingAs($admin)
            ->post(route('admin.install-shares.store'), [
                'lifetime' => 'date',
                'expires_on' => now()->subDay()->toDateString(),
            ])
            ->assertSessionHasErrors('expires_on');

        $this->actingAs($admin)
            ->post(route('admin.install-shares.store'), [
                'lifetime' => '7d',
                'max_views' => 0,
            ])
            ->assertSessionHasErrors('max_views');

        $this->assertSame(0, InstallShareLink::query()->count());
    }
}
