<?php

use App\Http\Controllers\Admin\AboutController;
use App\Http\Controllers\Admin\AccessRuleController;
use App\Http\Controllers\Admin\AddressBookController;
use App\Http\Controllers\Admin\AdminRoleController;
use App\Http\Controllers\Admin\AlarmController;
use App\Http\Controllers\Admin\ApiKeyController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\ClientConfigController;
use App\Http\Controllers\Admin\ConfirmController;
use App\Http\Controllers\Admin\ConsoleAuditController;
use App\Http\Controllers\Admin\ControlRoleController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeployTokenController;
use App\Http\Controllers\Admin\DeviceController;
use App\Http\Controllers\Admin\DeviceGroupController;
use App\Http\Controllers\Admin\GroupController;
use App\Http\Controllers\Admin\InstallShareController;
use App\Http\Controllers\Admin\LdapController;
use App\Http\Controllers\Admin\LogViewerController;
use App\Http\Controllers\Admin\OauthProviderController;
use App\Http\Controllers\Admin\PasskeyController;
use App\Http\Controllers\Admin\PasswordResetController;
use App\Http\Controllers\Admin\RecordingController;
use App\Http\Controllers\Admin\SessionController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\SetupGuideController;
use App\Http\Controllers\Admin\SsoRoleMappingController;
use App\Http\Controllers\Admin\StrategyController;
use App\Http\Controllers\Admin\SupportController;
use App\Http\Controllers\Admin\TwoFactorController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserSecurityController;
use App\Http\Controllers\Admin\WebClientController;
use App\Http\Controllers\Admin\WebhookController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InstallPageController;
use App\Http\Controllers\Me\AddressBookController as MeAddressBookController;
use App\Http\Controllers\Me\DeviceController as MeDeviceController;
use App\Http\Controllers\Me\ProfileController;
use App\Http\Controllers\Me\SessionController as MeSessionController;
use App\Http\Controllers\MetricsController;
use App\Http\Controllers\PublicInstallShareController;
use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use App\Support\PostLoginDestination;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// The site root sends a signed-in account to its own area: the console for administrators and
// delegated admins, the self-service area for everyone else. Guests keep the historical hop to
// `/admin`, whose own guest redirect lands on the sign-in page.
Route::get('/', function () {
    $user = Auth::user();

    return $user instanceof User
        ? redirect()->to(PostLoginDestination::homeUrl($user))
        : redirect('/admin');
});

// Prometheus metrics (token-gated in the controller; 404 when no token is configured).
Route::get('/metrics', [MetricsController::class, 'index'])->name('metrics');

// Container / load-balancer health: pings the database, 200 or 503, no details. The `web` group
// is dropped so a probe never starts a session, sets a cookie or writes a session row; the
// baseline security headers are kept explicitly. (`/up` stays the framework's DB-free liveness.)
Route::get('/healthz', HealthController::class)
    ->withoutMiddleware('web')
    ->middleware(SecurityHeaders::class)
    ->name('healthz');

/*
 * Public install link (`/s/<token>`): this server's install instructions for someone who has no
 * account here. Unauthenticated by design, so three things guard it — the server-wide switch
 * (default off), a per-IP rate limit, and a 32-byte token whose SHA-256 digest is all that is
 * stored. Every unusable token answers the same 404, and the response is `no-store`/`noindex`.
 */
Route::get('/s/{token}', [PublicInstallShareController::class, 'show'])
    ->middleware('throttle:install-share')
    ->name('install-share.show');

/*
 * Admin console (dark dashboard).
 */
Route::get('/admin/login', [AuthController::class, 'showLogin'])->name('admin.login');
Route::post('/admin/login', [AuthController::class, 'login']);

// Interactive SSO/OIDC sign-in for the console (e.g. Keycloak). Unauthenticated by design.
Route::get('/admin/sso/{op}', [AuthController::class, 'ssoRedirect'])->name('admin.sso.redirect');
Route::get('/admin/sso/{op}/callback', [AuthController::class, 'ssoCallback'])->name('admin.sso.callback');

// Post-password TOTP challenge — gated by a session marker, NOT `auth` (the user is logged
// out between supplying their password and their second factor). See TwoFactorController.
Route::get('/admin/2fa/challenge', [TwoFactorController::class, 'challenge'])->name('admin.2fa.challenge')->block(30, 10);
Route::post('/admin/2fa/challenge', [TwoFactorController::class, 'verifyChallenge'])->name('admin.2fa.challenge.verify')->block(30, 10);

// A registered passkey also satisfies that same deferred second factor.
Route::post('/admin/2fa/challenge/passkey/options', [TwoFactorController::class, 'challengePasskeyOptions'])->name('admin.2fa.challenge.passkey.options')->block(30, 10);
Route::post('/admin/2fa/challenge/passkey', [TwoFactorController::class, 'challengePasskey'])->name('admin.2fa.challenge.passkey')->block(30, 10);

// Passwordless sign-in with a passkey (WebAuthn), unauthenticated by design: the browser asks
// for a challenge, the authenticator signs it, and the assertion names the account.
Route::post('/admin/login/passkey/options', [PasskeyController::class, 'loginOptions'])->name('admin.login.passkey.options')->block(30, 10);
Route::post('/admin/login/passkey', [PasskeyController::class, 'login'])->name('admin.login.passkey')->block(30, 10);

// Console password recovery by email. Offered only when a real mail transport is configured
// (App\Support\MailAvailability); the link is a signed, single-use token valid for 30 minutes.
Route::get('/admin/password/forgot', [PasswordResetController::class, 'showForgot'])->name('admin.password.request')->block(30, 10);
Route::post('/admin/password/email', [PasswordResetController::class, 'send'])->name('admin.password.email')->block(30, 10);
Route::get('/admin/password/reset/{account}/{token}', [PasswordResetController::class, 'showForm'])
    ->whereNumber('account')->name('admin.password.reset')->block(30, 10);
Route::post('/admin/password/reset', [PasswordResetController::class, 'update'])->name('admin.password.update')->block(30, 10);

Route::middleware(['auth', 'admin', 'console.audit'])->group(function () {
    // Logout is available to any signed-in console user (no permission gate).
    Route::post('/admin/logout', [AuthController::class, 'logout'])->name('admin.logout');

    // Personal two-factor management. Mutations require a recent completed sign-in; removal also
    // requires the current factor unless that exact enrollment was proved during this sign-in.
    Route::get('/admin/2fa', [TwoFactorController::class, 'show'])->name('admin.2fa.show')->block(30, 10);
    Route::post('/admin/2fa/enable', [TwoFactorController::class, 'enable'])->name('admin.2fa.enable')->block(30, 10);
    Route::post('/admin/2fa/confirm', [TwoFactorController::class, 'confirm'])->name('admin.2fa.confirm')->block(30, 10);
    Route::delete('/admin/2fa/setup', [TwoFactorController::class, 'cancel'])->name('admin.2fa.cancel')->block(30, 10);
    Route::post('/admin/2fa/reauthenticate', [TwoFactorController::class, 'reauthenticate'])->name('admin.2fa.reauthenticate')->block(30, 10);
    Route::delete('/admin/2fa', [TwoFactorController::class, 'disable'])->name('admin.2fa.disable')->block(30, 10);

    // Confirmation step required before a sensitive change (App\Http\Middleware\EnsureSensitiveActionConfirmed).
    // The account proves one factor again — password, authenticator/recovery code or a passkey —
    // and the confirmation covers further sensitive actions for a short window.
    Route::get('/admin/confirm', [ConfirmController::class, 'show'])->name('admin.confirm.show')->block(30, 10);
    Route::post('/admin/confirm', [ConfirmController::class, 'store'])->name('admin.confirm.store')->block(30, 10);
    Route::post('/admin/confirm/passkey/options', [ConfirmController::class, 'passkeyOptions'])->name('admin.confirm.passkey.options')->block(30, 10);
    Route::post('/admin/confirm/passkey', [ConfirmController::class, 'passkey'])->name('admin.confirm.passkey')->block(30, 10);

    // Personal passkeys (WebAuthn): register, rename, remove. Mutations sit inside the same
    // recent-sign-in window as the authenticator-app controls.
    Route::post('/admin/2fa/passkeys/options', [PasskeyController::class, 'registrationOptions'])->name('admin.passkeys.options')->block(30, 10);
    Route::post('/admin/2fa/passkeys', [PasskeyController::class, 'store'])->name('admin.passkeys.store')->block(30, 10);
    Route::put('/admin/2fa/passkeys/{passkey}', [PasskeyController::class, 'update'])->whereNumber('passkey')->name('admin.passkeys.update')->block(30, 10);
    Route::delete('/admin/2fa/passkeys/{passkey}', [PasskeyController::class, 'destroy'])->whereNumber('passkey')->name('admin.passkeys.destroy')->block(30, 10);

    // Dashboard — real stats from the DashboardController.
    Route::get('/admin', [DashboardController::class, 'index'])->middleware('permission:dashboard.view')->name('admin.dashboard');
    // The same stat cards as JSON, for the console's polling refresh (see RD.livePoll).
    Route::get('/admin/dashboard/live', [DashboardController::class, 'live'])->middleware('permission:dashboard.view')->name('admin.dashboard.live');

    // Setup guide — a read-only checklist over the pages that configure the server, for
    // operators who do not yet know which of them matter or in what order.
    Route::get('/admin/setup', [SetupGuideController::class, 'index'])->middleware('permission:dashboard.view')->name('admin.setup');

    // Devices
    Route::get('/admin/devices', [DeviceController::class, 'index'])->middleware('permission:devices.view')->name('admin.devices.index');
    Route::get('/admin/devices/export', [DeviceController::class, 'export'])->middleware('permission:devices.view')->name('admin.devices.export');
    Route::get('/admin/devices/search', [DeviceController::class, 'search'])->middleware('permission:devices.view')->name('admin.devices.search');
    // Polled refresh of the current page of the inventory (same filters, same page).
    Route::get('/admin/devices/live', [DeviceController::class, 'live'])->middleware('permission:devices.view')->name('admin.devices.live');
    Route::post('/admin/devices/bulk', [DeviceController::class, 'bulkUpdate'])->middleware('permission:devices.edit')->name('admin.devices.bulk');
    // Bulk delete and bulk disconnect are their own endpoints rather than another `field` on the
    // assign bar: one is destructive and one is a session control with a different permission.
    Route::delete('/admin/devices/bulk-delete', [DeviceController::class, 'bulkDelete'])->middleware('permission:devices.edit')->name('admin.devices.bulk-delete');
    Route::post('/admin/devices/disconnect', [SessionController::class, 'disconnectMany'])->middleware('permission:sessions.edit')->name('admin.devices.disconnect-many');
    // Browser remote desktop. The frame route returns the viewer document itself; the
    // browser then speaks the RustDesk protocol straight to hbbs/hbbr over WebSocket, so
    // this application is never in the media path.
    // Before the {device} routes: 'diagnostics' would otherwise be bound as a device id.
    Route::get('/admin/support', [SupportController::class, 'show'])->middleware('permission:settings.view')->name('admin.support');
    Route::get('/admin/support/download', [SupportController::class, 'download'])->middleware('permission:settings.view')->name('admin.support.download');
    Route::get('/admin/about', [AboutController::class, 'index'])->middleware('permission:settings.view')->name('admin.about');
    // The application log, read-only and redacted. Same permission as the support report: the
    // log is that report's raw material, and it names devices and addresses.
    Route::get('/admin/logs', [LogViewerController::class, 'index'])->middleware('permission:settings.view')->name('admin.logs.index');
    Route::get('/admin/logs/download', [LogViewerController::class, 'download'])->middleware('permission:settings.view')->name('admin.logs.download');
    Route::get('/admin/web-client/diagnostics', [WebClientController::class, 'diagnostics'])->middleware('permission:settings.view')->name('admin.web-client.diagnostics');
    // The end-to-end relay check. A mutation of nothing but two outgoing sockets, yet gated
    // as a settings mutation: it must not be reachable by a read-only delegated admin, since
    // it dials an address this server is configured with.
    Route::post('/admin/web-client/diagnostics/relay-probe', [WebClientController::class, 'probeRelay'])->middleware('permission:settings.edit')->name('admin.web-client.diagnostics.relay-probe');
    Route::get('/admin/remote', [WebClientController::class, 'remote'])->middleware('permission:devices.view')->name('admin.remote');
    Route::get('/admin/remote/search', [WebClientController::class, 'searchPeers'])->middleware('permission:devices.view')->name('admin.remote.search');
    Route::get('/admin/remote/frame', [WebClientController::class, 'remoteFrame'])->middleware('permission:devices.view')->name('admin.remote.frame');
    Route::get('/admin/devices/{device}/connect', [WebClientController::class, 'show'])->middleware('permission:devices.view')->name('admin.devices.connect');
    Route::get('/admin/devices/{device}/connect/frame', [WebClientController::class, 'frame'])->middleware('permission:devices.view')->name('admin.devices.connect.frame');
    Route::get('/admin/devices/{device}/edit', [DeviceController::class, 'edit'])->middleware('permission:devices.view')->name('admin.devices.edit');
    Route::put('/admin/devices/{device}', [DeviceController::class, 'update'])->middleware('permission:devices.edit')->name('admin.devices.update');
    // A reinstall keeps the RustDesk id but not the uuid, so the device is refused until somebody
    // with device permission says "this is still the same machine".
    Route::post('/admin/devices/{device}/reset-identity', [DeviceController::class, 'resetIdentity'])->middleware('permission:devices.edit')->name('admin.devices.reset-identity');
    // Per-device force-disconnect: every connection this device has open, delivered on its next
    // heartbeat. It is a session control, so it needs `sessions.edit` like the sessions page.
    Route::post('/admin/devices/{device}/disconnect', [SessionController::class, 'disconnectDevice'])->middleware('permission:sessions.edit')->name('admin.devices.disconnect');
    Route::delete('/admin/devices/{device}', [DeviceController::class, 'destroy'])->middleware('permission:devices.edit')->name('admin.devices.destroy');

    // Users
    Route::get('/admin/users', [UserController::class, 'index'])->middleware('permission:users.view')->name('admin.users.index');
    Route::post('/admin/users/bulk', [UserController::class, 'bulkUpdate'])->middleware('permission:users.edit')->name('admin.users.bulk');
    Route::get('/admin/users/search', [UserController::class, 'search'])->middleware('permission:users.view')->name('admin.users.search');
    Route::get('/admin/users/create', [UserController::class, 'create'])->middleware('permission:users.edit')->name('admin.users.create');
    Route::post('/admin/users', [UserController::class, 'store'])->middleware('permission:users.edit')->name('admin.users.store');
    Route::get('/admin/users/{user}/edit', [UserController::class, 'edit'])->middleware('permission:users.view')->name('admin.users.edit');
    Route::put('/admin/users/{user}', [UserController::class, 'update'])->middleware('permission:users.edit')->name('admin.users.update');
    Route::put('/admin/users/{user}/password', [UserController::class, 'resetPassword'])->middleware(['permission:users.edit', 'sensitive.confirm'])->name('admin.users.password');
    Route::delete('/admin/users/{user}', [UserController::class, 'destroy'])->middleware(['permission:users.edit', 'sensitive.confirm'])->name('admin.users.destroy');
    // Security actions on one account: end a console session, revoke a client token, reset the
    // second factor, unlink a federated identity. They are separate endpoints because each is a
    // distinct recovery decision with its own confirmation, and because a form cannot express them
    // as fields of the account update.
    Route::delete('/admin/users/{user}/sessions/{session}', [UserSecurityController::class, 'revokeSession'])
        ->where('session', '[A-Za-z0-9]{8,128}')->middleware('permission:users.edit')->name('admin.users.sessions.destroy');
    Route::delete('/admin/users/{user}/sessions', [UserSecurityController::class, 'revokeSessions'])->middleware('permission:users.edit')->name('admin.users.sessions.destroy-all');
    Route::delete('/admin/users/{user}/tokens/{token}', [UserSecurityController::class, 'revokeToken'])->middleware('permission:users.edit')->name('admin.users.tokens.destroy');
    Route::delete('/admin/users/{user}/tokens', [UserSecurityController::class, 'revokeTokens'])->middleware('permission:users.edit')->name('admin.users.tokens.destroy-all');
    Route::post('/admin/users/{user}/two-factor/reset', [UserSecurityController::class, 'resetTwoFactor'])->middleware(['permission:users.edit', 'sensitive.confirm'])->name('admin.users.two-factor.reset');
    Route::delete('/admin/users/{user}/identities/{kind}/{identity}', [UserSecurityController::class, 'unlinkIdentity'])
        ->whereIn('kind', ['ldap', 'sso'])->whereNumber('identity')->middleware(['permission:users.edit', 'sensitive.confirm'])->name('admin.users.identities.destroy');

    // Groups (user groups)
    Route::get('/admin/groups/search', [GroupController::class, 'search'])->middleware('permission:groups.view')->name('admin.groups.search');
    Route::get('/admin/groups', [GroupController::class, 'index'])->middleware('permission:groups.view')->name('admin.groups.index');
    Route::get('/admin/groups/create', [GroupController::class, 'create'])->middleware('permission:groups.edit')->name('admin.groups.create');
    Route::post('/admin/groups', [GroupController::class, 'store'])->middleware('permission:groups.edit')->name('admin.groups.store');
    Route::get('/admin/groups/{group}/edit', [GroupController::class, 'edit'])->middleware('permission:groups.view')->name('admin.groups.edit');
    Route::put('/admin/groups/{group}', [GroupController::class, 'update'])->middleware('permission:groups.edit')->name('admin.groups.update');
    Route::delete('/admin/groups/{group}', [GroupController::class, 'destroy'])->middleware('permission:groups.edit')->name('admin.groups.destroy');

    // Device Groups
    Route::get('/admin/device-groups', [DeviceGroupController::class, 'index'])->middleware('permission:device_groups.view')->name('admin.device-groups.index');
    // Search action for the combobox pickers (a fleet has too many groups to list in a <select>).
    Route::get('/admin/device-groups/search', [DeviceGroupController::class, 'search'])->middleware('permission:device_groups.view')->name('admin.device-groups.search');
    Route::get('/admin/device-groups/create', [DeviceGroupController::class, 'create'])->middleware('permission:device_groups.edit')->name('admin.device-groups.create');
    Route::post('/admin/device-groups', [DeviceGroupController::class, 'store'])->middleware('permission:device_groups.edit')->name('admin.device-groups.store');
    Route::get('/admin/device-groups/{deviceGroup}/edit', [DeviceGroupController::class, 'edit'])->middleware('permission:device_groups.view')->name('admin.device-groups.edit');
    Route::put('/admin/device-groups/{deviceGroup}', [DeviceGroupController::class, 'update'])->middleware('permission:device_groups.edit')->name('admin.device-groups.update');
    Route::post('/admin/device-groups/{deviceGroup}/default', [DeviceGroupController::class, 'setDefault'])->middleware('permission:device_groups.edit')->name('admin.device-groups.default');
    Route::delete('/admin/device-groups/{deviceGroup}', [DeviceGroupController::class, 'destroy'])->middleware('permission:device_groups.edit')->name('admin.device-groups.destroy');

    // Address Books
    Route::get('/admin/address-books', [AddressBookController::class, 'index'])->middleware('permission:address_books.view')->name('admin.address-books.index');
    Route::get('/admin/address-books/{addressBook}', [AddressBookController::class, 'show'])->middleware('permission:address_books.view')->name('admin.address-books.show');
    Route::get('/admin/address-books/{addressBook}/export', [AddressBookController::class, 'exportPeers'])->middleware('permission:address_books.view')->name('admin.address-books.export');
    Route::post('/admin/address-books/{addressBook}/import', [AddressBookController::class, 'importPeers'])->middleware('permission:address_books.edit')->name('admin.address-books.import');
    Route::delete('/admin/address-books/{addressBook}', [AddressBookController::class, 'destroy'])->middleware('permission:address_books.edit')->name('admin.address-books.destroy');
    // Team sharing — mark a book shared + manage collaborators (read / read-write / full).
    Route::put('/admin/address-books/{addressBook}/sharing', [AddressBookController::class, 'updateSharing'])->middleware(['permission:address_books.edit', 'sensitive.confirm'])->name('admin.address-books.sharing');
    Route::post('/admin/address-books/{addressBook}/collaborators', [AddressBookController::class, 'storeCollaborator'])->middleware(['permission:address_books.edit', 'sensitive.confirm'])->name('admin.address-books.collaborators.store');
    Route::delete('/admin/address-books/collaborators/{collaborator}', [AddressBookController::class, 'destroyCollaborator'])->middleware('permission:address_books.edit')->name('admin.address-books.collaborators.destroy');
    // Peer add/edit/delete (RustDesk-client-style manager).
    Route::post('/admin/address-books/{addressBook}/peers', [AddressBookController::class, 'storePeer'])->middleware('permission:address_books.edit')->name('admin.address-books.peers.store');
    Route::put('/admin/address-books/peers/{peer}', [AddressBookController::class, 'updatePeer'])->middleware('permission:address_books.edit')->name('admin.address-books.peers.update');
    Route::delete('/admin/address-books/peers/{peer}', [AddressBookController::class, 'destroyPeer'])->middleware('permission:address_books.edit')->name('admin.address-books.peers.destroy');
    // Tag add/edit/delete.
    Route::post('/admin/address-books/{addressBook}/tags', [AddressBookController::class, 'storeTag'])->middleware('permission:address_books.edit')->name('admin.address-books.tags.store');
    Route::put('/admin/address-books/tags/{tag}', [AddressBookController::class, 'updateTag'])->middleware('permission:address_books.edit')->name('admin.address-books.tags.update');
    Route::delete('/admin/address-books/tags/{tag}', [AddressBookController::class, 'destroyTag'])->middleware('permission:address_books.edit')->name('admin.address-books.tags.destroy');

    // Strategies
    Route::get('/admin/strategies', [StrategyController::class, 'index'])->middleware('permission:strategies.view')->name('admin.strategies.index');
    Route::get('/admin/strategies/create', [StrategyController::class, 'create'])->middleware('permission:strategies.edit')->name('admin.strategies.create');
    Route::post('/admin/strategies', [StrategyController::class, 'store'])->middleware('permission:strategies.edit')->name('admin.strategies.store');
    Route::post('/admin/strategies/{strategy}/default', [StrategyController::class, 'setDefault'])->middleware('permission:strategies.edit')->name('admin.strategies.default');
    Route::get('/admin/strategies/{strategy}/edit', [StrategyController::class, 'edit'])->middleware('permission:strategies.view')->name('admin.strategies.edit');
    Route::get('/admin/strategies/{strategy}/custom-client.json', [StrategyController::class, 'exportCustomClient'])->middleware('permission:strategies.view')->name('admin.strategies.custom-client-export');
    Route::put('/admin/strategies/{strategy}', [StrategyController::class, 'update'])->middleware('permission:strategies.edit')->name('admin.strategies.update');
    // STUN reachability check: only the hosts already stored in this strategy are probed, and
    // the throttle keeps a stuck button from hammering a third-party STUN server.
    Route::post('/admin/strategies/{strategy}/ice-probe', [StrategyController::class, 'probeIce'])->middleware(['permission:strategies.edit', 'throttle:6,1'])->name('admin.strategies.ice-probe');
    Route::post('/admin/strategies/{strategy}/assignments', [StrategyController::class, 'storeAssignment'])->middleware('permission:strategies.edit')->name('admin.strategies.assignments.store');
    Route::delete('/admin/strategies/assignments/{assignment}', [StrategyController::class, 'destroyAssignment'])->middleware('permission:strategies.edit')->name('admin.strategies.assignments.destroy');
    Route::delete('/admin/strategies/{strategy}', [StrategyController::class, 'destroy'])->middleware('permission:strategies.edit')->name('admin.strategies.destroy');

    // Live sessions (active connections) + force-disconnect
    Route::get('/admin/sessions', [SessionController::class, 'index'])->middleware('permission:sessions.view')->name('admin.sessions.index');
    // Polled refresh: a session that ended has to leave the table without a page reload.
    Route::get('/admin/sessions/live', [SessionController::class, 'live'])->middleware('permission:sessions.view')->name('admin.sessions.live');
    Route::post('/admin/sessions/disconnect', [SessionController::class, 'disconnect'])->middleware('permission:sessions.edit')->name('admin.sessions.disconnect');

    // Audit logs (read-only)
    Route::get('/admin/audit/connections', [AuditController::class, 'connections'])->middleware('permission:audit.view')->name('admin.audit.connections');
    Route::get('/admin/audit/connections/export', [AuditController::class, 'exportConnections'])->middleware('permission:audit.view')->name('admin.audit.connections.export');
    Route::get('/admin/audit/files', [AuditController::class, 'files'])->middleware('permission:audit.view')->name('admin.audit.files');
    Route::get('/admin/audit/files/export', [AuditController::class, 'exportFiles'])->middleware('permission:audit.view')->name('admin.audit.files.export');
    Route::get('/admin/audit/logins', [AuditController::class, 'logins'])->middleware('permission:audit.view')->name('admin.audit.logins');
    Route::get('/admin/audit/logins/export', [AuditController::class, 'exportLogins'])->middleware('permission:audit.view')->name('admin.audit.logins.export');
    Route::get('/admin/console-audit', [ConsoleAuditController::class, 'index'])->middleware('permission:audit.view')->name('admin.console-audit.index');

    // Settings
    Route::get('/admin/settings', [SettingController::class, 'index'])->middleware('permission:settings.view')->name('admin.settings.index');
    Route::put('/admin/settings', [SettingController::class, 'update'])->middleware('permission:settings.edit')->name('admin.settings.update');
    Route::put('/admin/settings/smtp', [SettingController::class, 'updateSmtp'])->middleware('permission:settings.edit')->name('admin.settings.smtp');
    Route::put('/admin/settings/announcement', [SettingController::class, 'updateAnnouncement'])->middleware('permission:settings.edit')->name('admin.settings.announcement');

    // Recordings
    Route::get('/admin/recordings', [RecordingController::class, 'index'])->middleware('permission:recordings.view')->name('admin.recordings.index');
    Route::get('/admin/recordings/{recording}/download', [RecordingController::class, 'download'])->middleware('permission:recordings.view')->name('admin.recordings.download');
    Route::delete('/admin/recordings/{recording}', [RecordingController::class, 'destroy'])->middleware('permission:recordings.edit')->name('admin.recordings.destroy');

    // Alarms
    Route::get('/admin/alarms', [AlarmController::class, 'index'])->middleware('permission:alarms.view')->name('admin.alarms.index');
    Route::delete('/admin/alarms/{alarm}', [AlarmController::class, 'destroy'])->middleware('permission:alarms.edit')->name('admin.alarms.destroy');

    // OAuth / OIDC providers (client SSO login configuration)
    Route::get('/admin/oauth-providers', [OauthProviderController::class, 'index'])->middleware('permission:oauth.view')->name('admin.oauth-providers.index');
    Route::get('/admin/oauth-providers/create', [OauthProviderController::class, 'create'])->middleware('permission:oauth.edit')->name('admin.oauth-providers.create');
    Route::post('/admin/oauth-providers', [OauthProviderController::class, 'store'])->middleware(['permission:oauth.edit', 'sensitive.confirm'])->name('admin.oauth-providers.store');
    Route::get('/admin/oauth-providers/{oauthProvider}/edit', [OauthProviderController::class, 'edit'])->middleware('permission:oauth.view')->name('admin.oauth-providers.edit');
    Route::put('/admin/oauth-providers/{oauthProvider}', [OauthProviderController::class, 'update'])->middleware(['permission:oauth.edit', 'sensitive.confirm'])->name('admin.oauth-providers.update');
    Route::delete('/admin/oauth-providers/{oauthProvider}', [OauthProviderController::class, 'destroy'])->middleware(['permission:oauth.edit', 'sensitive.confirm'])->name('admin.oauth-providers.destroy');

    // LDAP / Active Directory (read-only status + connection test; configured via env)
    Route::get('/admin/ldap', [LdapController::class, 'index'])->middleware('permission:ldap.view')->name('admin.ldap.index');
    Route::post('/admin/ldap/test', [LdapController::class, 'test'])->middleware('permission:ldap.view')->name('admin.ldap.test');

    // Deploy tokens + device approval
    Route::get('/admin/deploy-tokens', [DeployTokenController::class, 'index'])->middleware('permission:deploy.view')->name('admin.deploy-tokens.index');
    Route::post('/admin/deploy-tokens', [DeployTokenController::class, 'store'])->middleware('permission:deploy.edit')->name('admin.deploy-tokens.store');
    Route::delete('/admin/deploy-tokens/{deployToken}', [DeployTokenController::class, 'destroy'])->middleware('permission:deploy.edit')->name('admin.deploy-tokens.destroy');
    Route::get('/admin/client-config', [ClientConfigController::class, 'index'])->middleware('permission:deploy.view')->name('admin.client-config.index');
    Route::post('/admin/client-config', [ClientConfigController::class, 'generate'])->middleware('permission:deploy.view')->name('admin.client-config.generate');
    Route::get('/admin/client-config/options', [ClientConfigController::class, 'options'])->middleware('permission:deploy.view')->name('admin.client-config.options');
    Route::post('/admin/client-config/options', [ClientConfigController::class, 'build'])->middleware('permission:deploy.view')->name('admin.client-config.build');

    // Public install links — the `/s/<token>` addresses handed to people without an account.
    // Reading the page is a deploy-view job; minting, revoking and the server-wide switch are
    // server-wide actions and need `deploy.share` from an unrestricted administrator.
    Route::get('/admin/install-shares', [InstallShareController::class, 'index'])->middleware('permission:deploy.view')->name('admin.install-shares.index');
    Route::put('/admin/install-shares/setting', [InstallShareController::class, 'setting'])->middleware('permission:deploy.share')->name('admin.install-shares.setting');
    Route::post('/admin/install-shares', [InstallShareController::class, 'store'])->middleware('permission:deploy.share')->name('admin.install-shares.store');
    Route::delete('/admin/install-shares/{installShare}', [InstallShareController::class, 'revoke'])->middleware('permission:deploy.share')->name('admin.install-shares.revoke');

    // Outbound webhooks / notifications (Slack / Telegram / generic JSON).
    Route::get('/admin/webhooks', [WebhookController::class, 'index'])->middleware('permission:webhooks.view')->name('admin.webhooks.index');
    Route::post('/admin/webhooks', [WebhookController::class, 'store'])->middleware('permission:webhooks.edit')->name('admin.webhooks.store');
    Route::put('/admin/webhooks/{webhook}', [WebhookController::class, 'update'])->middleware('permission:webhooks.edit')->name('admin.webhooks.update');
    Route::post('/admin/webhooks/{webhook}/toggle', [WebhookController::class, 'toggle'])->middleware('permission:webhooks.edit')->name('admin.webhooks.toggle');
    Route::post('/admin/webhooks/{webhook}/test', [WebhookController::class, 'test'])->middleware('permission:webhooks.edit')->name('admin.webhooks.test');
    Route::get('/admin/webhooks/{webhook}/deliveries', [WebhookController::class, 'deliveries'])->middleware('permission:webhooks.view')->name('admin.webhooks.deliveries');
    Route::post('/admin/webhooks/deliveries/{delivery}/resend', [WebhookController::class, 'resend'])->middleware('permission:webhooks.edit')->name('admin.webhooks.deliveries.resend');
    Route::delete('/admin/webhooks/{webhook}', [WebhookController::class, 'destroy'])->middleware('permission:webhooks.edit')->name('admin.webhooks.destroy');

    // Scoped API keys for the admin REST API (/api/v1).
    Route::get('/admin/api-keys', [ApiKeyController::class, 'index'])->middleware('permission:api_keys.view')->name('admin.api-keys.index');
    Route::post('/admin/api-keys', [ApiKeyController::class, 'store'])->middleware(['permission:api_keys.edit', 'sensitive.confirm'])->name('admin.api-keys.store');
    Route::post('/admin/api-keys/{apiKey}/rotate', [ApiKeyController::class, 'rotate'])->middleware(['permission:api_keys.edit', 'sensitive.confirm'])->name('admin.api-keys.rotate');
    Route::delete('/admin/api-keys/{apiKey}', [ApiKeyController::class, 'destroy'])->middleware('permission:api_keys.edit')->name('admin.api-keys.destroy');
    Route::get('/admin/devices/pending', [DeployTokenController::class, 'pending'])->middleware('permission:deploy.view')->name('admin.devices.pending');
    Route::put('/admin/devices/{device}/approve', [DeployTokenController::class, 'approve'])->middleware('permission:deploy.edit')->name('admin.devices.approve');
    Route::delete('/admin/devices/{device}/reject', [DeployTokenController::class, 'reject'])->middleware('permission:deploy.edit')->name('admin.devices.reject');

    // Admin Roles (delegated console permissions, Admin Role Layer 3)
    Route::get('/admin/roles', [AdminRoleController::class, 'index'])->middleware('permission:roles.view')->name('admin.roles.index');
    Route::get('/admin/roles/create', [AdminRoleController::class, 'create'])->middleware('permission:roles.edit')->name('admin.roles.create');
    Route::post('/admin/roles', [AdminRoleController::class, 'store'])->middleware(['permission:roles.edit', 'sensitive.confirm'])->name('admin.roles.store');
    Route::get('/admin/roles/{role}/edit', [AdminRoleController::class, 'edit'])->middleware('permission:roles.view')->name('admin.roles.edit');
    Route::put('/admin/roles/{role}', [AdminRoleController::class, 'update'])->middleware(['permission:roles.edit', 'sensitive.confirm'])->name('admin.roles.update');
    Route::delete('/admin/roles/{role}', [AdminRoleController::class, 'destroy'])->middleware(['permission:roles.edit', 'sensitive.confirm'])->name('admin.roles.destroy');

    // SSO role mappings (identity-provider group grants a console role). Viewing is delegable;
    // authoring decides who becomes an administrator and stays full-admin-only in the controller.
    Route::get('/admin/sso-role-mappings', [SsoRoleMappingController::class, 'index'])->middleware('permission:sso_mappings.view')->name('admin.sso-role-mappings.index');
    Route::get('/admin/sso-role-mappings/create', [SsoRoleMappingController::class, 'create'])->middleware('permission:sso_mappings.view')->name('admin.sso-role-mappings.create');
    Route::post('/admin/sso-role-mappings', [SsoRoleMappingController::class, 'store'])->middleware(['permission:sso_mappings.view', 'sensitive.confirm'])->name('admin.sso-role-mappings.store');
    Route::get('/admin/sso-role-mappings/{ssoRoleMapping}/edit', [SsoRoleMappingController::class, 'edit'])->middleware('permission:sso_mappings.view')->name('admin.sso-role-mappings.edit');
    Route::put('/admin/sso-role-mappings/{ssoRoleMapping}', [SsoRoleMappingController::class, 'update'])->middleware(['permission:sso_mappings.view', 'sensitive.confirm'])->name('admin.sso-role-mappings.update');
    Route::delete('/admin/sso-role-mappings/{ssoRoleMapping}', [SsoRoleMappingController::class, 'destroy'])->middleware(['permission:sso_mappings.view', 'sensitive.confirm'])->name('admin.sso-role-mappings.destroy');

    // Connection rules — the enforced allow/deny list, the default action, and the
    // "can user X reach device Y?" tester that runs the same evaluator enforcement uses.
    // Writing is full-admin-only in the controller; a rule can grant any user any device.
    Route::get('/admin/access-rules', [AccessRuleController::class, 'index'])->middleware('permission:access_rules.view')->name('admin.access-rules.index');
    Route::get('/admin/access-rules/create', [AccessRuleController::class, 'create'])->middleware('permission:access_rules.edit')->name('admin.access-rules.create');
    Route::post('/admin/access-rules', [AccessRuleController::class, 'store'])->middleware('permission:access_rules.edit')->name('admin.access-rules.store');
    // Literal paths before the {accessRule} binding, so neither is captured as a rule id.
    Route::put('/admin/access-rules/default-action', [AccessRuleController::class, 'updateDefaultAction'])->middleware('permission:access_rules.edit')->name('admin.access-rules.default-action');
    Route::post('/admin/access-rules/test', [AccessRuleController::class, 'test'])->middleware('permission:access_rules.view')->name('admin.access-rules.test');
    Route::get('/admin/access-rules/{accessRule}/edit', [AccessRuleController::class, 'edit'])->middleware('permission:access_rules.view')->name('admin.access-rules.edit');
    Route::put('/admin/access-rules/{accessRule}', [AccessRuleController::class, 'update'])->middleware('permission:access_rules.edit')->name('admin.access-rules.update');
    Route::delete('/admin/access-rules/{accessRule}', [AccessRuleController::class, 'destroy'])->middleware('permission:access_rules.edit')->name('admin.access-rules.destroy');

    // Control roles — named in-session permission sets attached to an allow rule. Recorded and
    // shown today; "not enforced yet" because no supported client accepts a per-session set.
    Route::get('/admin/control-roles', [ControlRoleController::class, 'index'])->middleware('permission:access_rules.view')->name('admin.control-roles.index');
    Route::get('/admin/control-roles/create', [ControlRoleController::class, 'create'])->middleware('permission:access_rules.edit')->name('admin.control-roles.create');
    Route::post('/admin/control-roles', [ControlRoleController::class, 'store'])->middleware('permission:access_rules.edit')->name('admin.control-roles.store');
    Route::get('/admin/control-roles/{controlRole}/edit', [ControlRoleController::class, 'edit'])->middleware('permission:access_rules.view')->name('admin.control-roles.edit');
    Route::put('/admin/control-roles/{controlRole}', [ControlRoleController::class, 'update'])->middleware('permission:access_rules.edit')->name('admin.control-roles.update');
    Route::delete('/admin/control-roles/{controlRole}', [ControlRoleController::class, 'destroy'])->middleware('permission:access_rules.edit')->name('admin.control-roles.destroy');
});

/*
 * Self-service area (`/me`) — every signed-in account, administrators included.
 *
 * Nothing here is authorised by a console permission: each controller scopes its queries to the
 * signed-in account, so holding no admin role grants access to your own records and nothing
 * else. `me.account` refuses a session whose account was disabled or is still unverified;
 * `EnsureCredentialVersion` (web group) already signs out sessions older than the last password
 * replacement.
 */
Route::middleware(['auth', 'me.account'])->prefix('me')->name('me.')->group(function () {
    // Profile & security: own password, own second factor, linked identities.
    Route::get('/', [ProfileController::class, 'index'])->name('index');
    Route::post('/password', [ProfileController::class, 'updatePassword'])->name('password.update');

    // The same TOTP implementation the console uses, rendered in the self-service shell.
    Route::get('/two-factor', [TwoFactorController::class, 'show'])->name('two-factor.show');
    Route::post('/two-factor/enable', [TwoFactorController::class, 'enable'])->name('two-factor.enable');
    Route::post('/two-factor/confirm', [TwoFactorController::class, 'confirm'])->name('two-factor.confirm');
    Route::delete('/two-factor/setup', [TwoFactorController::class, 'cancel'])->name('two-factor.cancel');
    Route::post('/two-factor/reauthenticate', [TwoFactorController::class, 'reauthenticate'])->name('two-factor.reauthenticate');
    Route::delete('/two-factor', [TwoFactorController::class, 'disable'])->name('two-factor.disable');

    // Sessions: browser sign-ins and RustDesk client tokens belonging to this account.
    Route::get('/sessions', [MeSessionController::class, 'index'])->name('sessions.index');
    Route::delete('/sessions/client', [MeSessionController::class, 'destroyAllClientTokens'])->name('sessions.client.destroy-all');
    Route::delete('/sessions/client/{token}', [MeSessionController::class, 'destroyClientToken'])->name('sessions.client.destroy');
    Route::delete('/sessions/console', [MeSessionController::class, 'destroyOtherConsoleSessions'])->name('sessions.console.destroy-others');
    Route::delete('/sessions/console/{session}', [MeSessionController::class, 'destroyConsoleSession'])->name('sessions.console.destroy');

    // Devices this account owns.
    Route::get('/devices', [MeDeviceController::class, 'index'])->name('devices.index');
    Route::put('/devices/{device}', [MeDeviceController::class, 'update'])->name('devices.update');

    // Address books: the personal book plus shared books this account collaborates on.
    Route::get('/address-books', [MeAddressBookController::class, 'index'])->name('address-books.index');
    Route::post('/address-books/{addressBook}/peers', [MeAddressBookController::class, 'storePeer'])->name('address-books.peers.store');
    Route::put('/address-books/peers/{peer}', [MeAddressBookController::class, 'updatePeer'])->name('address-books.peers.update');
    Route::delete('/address-books/peers/{peer}', [MeAddressBookController::class, 'destroyPeer'])->name('address-books.peers.destroy');
    Route::post('/address-books/{addressBook}/tags', [MeAddressBookController::class, 'storeTag'])->name('address-books.tags.store');
    Route::put('/address-books/tags/{tag}', [MeAddressBookController::class, 'updateTag'])->name('address-books.tags.update');
    Route::delete('/address-books/tags/{tag}', [MeAddressBookController::class, 'destroyTag'])->name('address-books.tags.destroy');
    Route::get('/address-books/{addressBook}', [MeAddressBookController::class, 'show'])->name('address-books.show');

    // How to install the client on this machine. Any signed-in account may see it: it shows the
    // same content a public share link does and no console data at all.
    Route::get('/install', [InstallPageController::class, 'show'])->name('install');

    // Sign out is available to every account; the console's own logout route stays admin-only.
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
});
