<?php

namespace Tests\Feature;

use App\Models\AuditConn;
use App\Models\Device;
use App\Models\User;
use App\Models\WebClientSession;
use App\Services\WebClientSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * A connection started from the browser viewer names the panel user who started it.
 *
 * The viewer connects to hbbs itself, so the controlled device reports the viewer id it was given
 * in its own connection audit (`{"peer": [my_id, my_name]}`). This server minted that id for one
 * session of one user; this test pins that the row is attributed from that id alone, that an
 * unknown or expired id attributes nothing, and that the console shows the operator.
 */
class WebClientSessionAttributionTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $username, bool $admin = false): User
    {
        return User::create([
            'username' => $username, 'password' => 'secret12345',
            'is_admin' => $admin, 'status' => User::STATUS_NORMAL,
        ]);
    }

    private function device(): Device
    {
        return Device::create([
            'rustdesk_id' => 'viewed-device', 'uuid' => 'viewed-uuid', 'approved' => true,
            'hostname' => 'Reception',
        ]);
    }

    private function viewerSession(User $actor, string $viewerId): WebClientSession
    {
        return WebClientSession::create([
            'user_id' => $actor->id,
            'viewer_id' => $viewerId,
            'target_peer_id' => 'viewed-device',
        ]);
    }

    /**
     * @param  list<string>  $peer
     */
    private function reportConnection(array $peer, int $connId = 11): void
    {
        $this->postJson('/api/audit/conn', [
            'id' => 'viewed-device',
            'uuid' => 'viewed-uuid',
            'conn_id' => $connId,
            'session_id' => 900 + $connId,
            'action' => 'new',
            'peer' => $peer,
            'type' => 1,
            'ip' => '203.0.113.9',
        ])->assertOk();
    }

    public function test_a_connection_from_a_viewer_id_is_attributed_to_its_panel_user(): void
    {
        $this->device();
        $operator = $this->user('alice', true);
        $this->viewerSession($operator, 'wc-0123456789ab');

        $this->reportConnection(['wc-0123456789ab', 'alice']);

        $row = AuditConn::query()->sole();
        $this->assertNotNull($row->web_client_session_id);
        $this->assertSame($operator->id, $row->browserOperator()?->id);
        $this->assertSame('alice', $row->from_name);
    }

    public function test_the_connections_page_names_the_browser_operator(): void
    {
        $this->device();
        $operator = $this->user('alice', true);
        $this->viewerSession($operator, 'wc-0123456789ab');
        $this->reportConnection(['wc-0123456789ab', 'alice']);

        $this->actingAs($operator)->get(route('admin.audit.connections'))
            ->assertOk()
            ->assertSee('Browser · alice');
    }

    public function test_an_installed_client_is_not_attributed_to_anybody(): void
    {
        $this->device();
        $this->viewerSession($this->user('alice', true), 'wc-0123456789ab');

        $this->reportConnection(['345890346', 'workstation']);

        $row = AuditConn::query()->sole();
        $this->assertNull($row->web_client_session_id);
        $this->assertNull($row->browserOperator());
    }

    public function test_a_viewer_id_that_was_never_minted_here_attributes_nothing(): void
    {
        $this->device();
        $this->viewerSession($this->user('alice', true), 'wc-0123456789ab');

        // A client claiming a viewer-shaped id must not be able to borrow somebody's name.
        $this->reportConnection(['wc-ffffffffffff', 'alice']);

        $this->assertNull(AuditConn::query()->sole()->web_client_session_id);
    }

    public function test_an_old_viewer_id_no_longer_attributes_a_session(): void
    {
        $this->device();
        $operator = $this->user('alice', true);
        $session = $this->viewerSession($operator, 'wc-0123456789ab');
        $session->forceFill([
            'created_at' => now()->subHours(WebClientSession::ATTRIBUTION_WINDOW_HOURS + 1),
        ])->save();

        $this->reportConnection(['wc-0123456789ab', 'alice']);

        $this->assertNull(AuditConn::query()->sole()->web_client_session_id);
    }

    public function test_the_service_refuses_ids_it_did_not_mint(): void
    {
        $this->assertNull(app(WebClientSessions::class)->resolve('345890346'));
        $this->assertNull(app(WebClientSessions::class)->resolve(''));
        $this->assertNull(app(WebClientSessions::class)->resolve(null));

        $actor = $this->user('bob', true);
        $session = app(WebClientSessions::class)->start($actor, Request::create('/admin/remote', 'GET'), 'peer-1');
        $this->assertSame($session->id, app(WebClientSessions::class)->resolve($session->viewer_id)?->id);
    }
}
