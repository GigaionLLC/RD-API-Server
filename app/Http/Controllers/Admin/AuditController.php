<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ExportsCsv;
use App\Http\Controllers\Controller;
use App\Models\AuditConn;
use App\Models\AuditFile;
use App\Models\LoginLog;
use App\Models\User;
use App\Services\AdminScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Read-only audit views: connection, file-transfer, and login logs, each with a CSV export
 * that honours the current search filter.
 */
class AuditController extends Controller
{
    use ExportsCsv;

    public function __construct(private readonly AdminScopeService $scope) {}

    public function connections(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $action = $request->query('action');

        $logs = $this->connectionsQuery($request->user(), $q, is_string($action) ? $action : null)
            ->paginate(30)
            ->appends($request->query());

        return view('admin.audit.connections', compact('logs', 'q', 'action'));
    }

    public function exportConnections(Request $request): StreamedResponse
    {
        $action = $request->query('action');
        $query = $this->connectionsQuery(
            $request->user(),
            trim((string) $request->query('q', '')),
            is_string($action) ? $action : null,
        );

        return $this->streamCsv('connection-audit', [
            'time', 'action', 'peer_id', 'from_peer', 'from_name', 'ip', 'session_id', 'conn_id',
            'primary_auth', 'two_factor', 'conn_audit_ref', 'note',
        ], $query, fn (AuditConn $r): array => [
            (string) $r->created_at, $r->action, $r->peer_id, $r->from_peer, $r->from_name,
            $r->ip, $r->session_id, $r->conn_id,
            $r->primaryAuthLabel(), $r->twoFactorLabel(), $r->conn_audit_ref, $r->note,
        ]);
    }

    public function files(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));

        $logs = $this->filesQuery($request->user(), $q)->paginate(30)->appends($request->query());

        return view('admin.audit.files', compact('logs', 'q'));
    }

    public function exportFiles(Request $request): StreamedResponse
    {
        $query = $this->filesQuery($request->user(), trim((string) $request->query('q', '')));

        return $this->streamCsv('file-audit', [
            'time', 'peer_id', 'from_peer', 'from_name', 'info', 'is_file', 'path', 'type', 'ip', 'num',
        ], $query, fn (AuditFile $r): array => [
            (string) $r->created_at, $r->peer_id, $r->from_peer, $r->from_name, $r->info,
            $r->is_file ? 'file' : 'dir', $r->path, $r->type, $r->ip, $r->num,
        ]);
    }

    public function logins(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $status = $this->loginStatusFilter($request);

        $logs = $this->loginsQuery($request->user(), $q, $status)->paginate(30)->appends($request->query());

        return view('admin.audit.logins', compact('logs', 'q', 'status'));
    }

    public function exportLogins(Request $request): StreamedResponse
    {
        $query = $this->loginsQuery($request->user(), trim((string) $request->query('q', '')), $this->loginStatusFilter($request));

        return $this->streamCsv('login-audit', [
            'time', 'result', 'method', 'reason', 'user', 'attempted_name', 'client', 'device_id', 'platform', 'ip', 'user_agent',
        ], $query, fn (LoginLog $r): array => [
            (string) $r->created_at, $r->status, $r->method, $r->failure_reason, $r->user->username ?? '', $r->username,
            $r->client, $r->device_id, $r->platform, $r->ip, $r->user_agent,
        ]);
    }

    private function loginStatusFilter(Request $request): ?string
    {
        $status = $request->query('status');

        return in_array($status, [LoginLog::STATUS_SUCCESS, LoginLog::STATUS_FAILURE], true) ? $status : null;
    }

    // --- Query builders (shared by the view + CSV export) -------------------------------

    /**
     * @return Builder<AuditConn>
     */
    private function connectionsQuery(User $actor, string $q, ?string $action): Builder
    {
        return $this->scope->scopePeerRecords(AuditConn::query(), $actor, 'audit.view')
            // Two extra queries per page, not per row: the operator behind a browser-viewer
            // connection comes from the session this server minted (App\Services\WebClientSessions).
            ->with('webClientSession.user:id,username')
            ->when($q !== '', fn (Builder $query) => $query->where(fn (Builder $w) => $w
                ->where('peer_id', 'like', "%{$q}%")
                ->orWhere('from_peer', 'like', "%{$q}%")
                ->orWhere('from_name', 'like', "%{$q}%")
                ->orWhere('ip', 'like', "%{$q}%")))
            ->when(in_array($action, [AuditConn::ACTION_NEW, AuditConn::ACTION_CLOSE], true),
                fn (Builder $query) => $query->where('action', $action))
            ->orderByDesc('created_at');
    }

    /**
     * @return Builder<AuditFile>
     */
    private function filesQuery(User $actor, string $q): Builder
    {
        return $this->scope->scopePeerRecords(AuditFile::query(), $actor, 'audit.view')
            ->when($q !== '', fn (Builder $query) => $query->where(fn (Builder $w) => $w
                ->where('peer_id', 'like', "%{$q}%")
                ->orWhere('from_peer', 'like', "%{$q}%")
                ->orWhere('from_name', 'like', "%{$q}%")
                ->orWhere('path', 'like', "%{$q}%")
                ->orWhere('ip', 'like', "%{$q}%")))
            ->orderByDesc('created_at');
    }

    /**
     * @return Builder<LoginLog>
     */
    private function loginsQuery(User $actor, string $q, ?string $status = null): Builder
    {
        return $this->scope->scopeUserOwnedRecords(LoginLog::query(), $actor, 'audit.view')
            ->with('user:id,username')
            ->when($q !== '', fn (Builder $query) => $query->where(fn (Builder $w) => $w
                ->where('client', 'like', "%{$q}%")
                ->orWhere('username', 'like', "%{$q}%")
                ->orWhere('device_id', 'like', "%{$q}%")
                ->orWhere('ip', 'like', "%{$q}%")
                ->orWhere('platform', 'like', "%{$q}%")))
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
