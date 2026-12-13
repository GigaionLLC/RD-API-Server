<?php

namespace Tests\Feature;

use App\Models\AuditConn;
use App\Models\ConsoleAudit;
use App\Models\LoginLog;
use App\Models\MailLog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Audit retention: `audit:prune` deletes rows older than each window, keeps everything when a
 * window is 0, and never deletes the row of a connection session that is still open.
 */
class AuditPruneTest extends TestCase
{
    use RefreshDatabase;

    private function conn(string $peer, int $ageDays, string $action = 'new', int $session = 1): AuditConn
    {
        $row = AuditConn::create([
            'action' => $action, 'conn_id' => 1, 'session_id' => (string) $session, 'peer_id' => $peer, 'ip' => '10.0.0.1',
        ]);
        $row->forceFill(['created_at' => now()->subDays($ageDays)])->save();

        return $row;
    }

    /** A finished session: its "new" row plus the matching "close" row. */
    private function closedSession(string $peer, int $ageDays): AuditConn
    {
        $new = $this->conn($peer, $ageDays);
        $this->conn($peer, $ageDays, 'close');

        return $new;
    }

    public function test_default_audit_window_is_finite(): void
    {
        $this->assertSame(180, (int) config('rustdesk.audit_retention_days'));
        $this->assertSame(365, (int) config('rustdesk.console_audit_retention_days'));
        $this->assertSame(90, (int) config('rustdesk.mail_log_retention_days'));
    }

    public function test_prune_removes_rows_older_than_the_window(): void
    {
        $old = $this->closedSession('old', 100);
        $recent = $this->closedSession('recent', 5);

        Artisan::call('audit:prune', ['--days' => 30]);

        $this->assertModelMissing($old);
        $this->assertSame(0, AuditConn::where('peer_id', 'old')->count());
        $this->assertModelExists($recent);
    }

    public function test_an_open_session_is_never_pruned(): void
    {
        $open = $this->conn('still-open', 400, 'new', 7);
        // A closed session on the same peer with another session id does not close this one.
        $closed = $this->closedSession('still-open', 400);

        $this->travel(1)->days();
        Artisan::call('audit:prune', ['--days' => 30]);

        $this->assertModelExists($open);
        $this->assertModelMissing($closed);
    }

    public function test_prune_is_a_noop_when_disabled(): void
    {
        config(['rustdesk.audit_retention_days' => 0]);
        $old = $this->closedSession('old', 100);

        Artisan::call('audit:prune'); // uses config (0 = keep forever)

        $this->assertModelExists($old);
    }

    public function test_prune_uses_config_window(): void
    {
        config(['rustdesk.audit_retention_days' => 30]);
        $old = $this->closedSession('old', 100);
        $login = LoginLog::create(['type' => 'account', 'client' => 'webadmin', 'status' => 'failure']);
        $login->forceFill(['created_at' => now()->subDays(31)])->save();

        Artisan::call('audit:prune');

        $this->assertModelMissing($old);
        $this->assertModelMissing($login);
    }

    public function test_console_audit_and_mail_log_have_their_own_windows(): void
    {
        config(['rustdesk.console_audit_retention_days' => 365, 'rustdesk.mail_log_retention_days' => 90]);
        $console = ConsoleAudit::create(['method' => 'POST', 'route_name' => 'x', 'path' => '/admin/x', 'ip' => '10.0.0.1']);
        $mail = MailLog::create(['from_address' => 'noreply@example.com', 'to_address' => 'a@example.com', 'subject' => 's', 'contents' => 'c', 'status' => 1]);

        $this->travel(100)->days();
        Artisan::call('audit:prune');
        $this->assertModelExists($console);
        $this->assertModelMissing($mail);

        $this->travel(300)->days();
        Artisan::call('audit:prune');
        $this->assertModelMissing($console);
    }

    public function test_zero_keeps_console_audit_and_mail_log_forever(): void
    {
        config(['rustdesk.console_audit_retention_days' => 0, 'rustdesk.mail_log_retention_days' => 0]);
        $console = ConsoleAudit::create(['method' => 'POST', 'route_name' => 'x', 'path' => '/admin/x', 'ip' => '10.0.0.1']);
        $mail = MailLog::create(['from_address' => 'noreply@example.com', 'to_address' => 'a@example.com', 'subject' => 's', 'contents' => 'c', 'status' => 1]);

        $this->travel(2000)->days();
        Artisan::call('audit:prune');

        $this->assertModelExists($console);
        $this->assertModelExists($mail);
    }

    public function test_both_prune_commands_are_scheduled(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($e): string => (string) $e->command)->implode("\n");

        $this->assertStringContainsString('audit:prune', $commands);
        $this->assertStringContainsString('rd:prune-expired', $commands);
    }
}
