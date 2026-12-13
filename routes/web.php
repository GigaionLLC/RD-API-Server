<?php

use App\Http\Controllers\Admin\AddressBookController;
use App\Http\Controllers\Admin\AdminRoleController;
use App\Http\Controllers\Admin\AlarmController;
use App\Http\Controllers\Admin\ApiKeyController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\ClientConfigController;
use App\Http\Controllers\Admin\ConfirmController;
use App\Http\Controllers\Admin\ConsoleAuditController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeployTokenController;
use App\Http\Controllers\Admin\DeviceController;
use App\Http\Controllers\Admin\DeviceGroupController;
use App\Http\Controllers\Admin\GroupController;
use App\Http\Controllers\Admin\LdapController;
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
use App\Http\Controllers\Admin\WebClientController;
use App\Http\Controllers\Admin\WebhookController;
use App\Http\Controllers\MetricsController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

// Prometheus metrics (token-gated in the controller; 404 when no token is configured).
Route::get('/metrics', [MetricsController::class, 'index'])->name('metrics');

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

    // Setup guide — a read-only checklist over the pages that configure the server, for
    // operators who do not yet know which of them matter or in what order.
    Route::get('/admin/setup', [SetupGuideController::class, 'index'])->middleware('permission:dashboard.view')->name('admin.setup');

    // Devices
    Route::get('/admin/devices', [DeviceController::class, 'index'])->middleware('permission:devices.view')->name('admin.devices.index');
    Route::get('/admin/devices/export', [DeviceController::class, 'export'])->middleware('permission:devices.view')->name('admin.devices.export');
    Route::get('/admin/devices/search', [DeviceController::class, 'search'])->middleware('permission:devices.view')->name('admin.devices.search');
    Route::post('/admin/devices/bulk', [DeviceController::class, 'bulkUpdate'])->middleware('permission:devices.edit')->name('admin.devices.bulk');
    // Browser remote desktop. The frame route returns the viewer document itself; the
    // browser then speaks the RustDesk protocol straight to hbbs/hbbr over WebSocket, so
    // this application is never in the media path.
    // Before the {device} routes: 'diagnostics' would otherwise be bound as a device id.
    Route::get('/admin/support', [SupportController::class, 'show'])->middleware('permission:settings.view')->name('admin.support');
    Route::get('/admin/support/download', [SupportController::class, 'download'])->middleware('permission:settings.view')->name('admin.support.download');
    Route::get('/admin/web-client/diagnostics', [WebClientController::class, 'diagnostics'])->middleware('permission:settings.view')->name('admin.web-client.diagnostics');
    Route::get('/admin/remote', [WebClientController::class, 'remote'])->middleware('permission:devices.view')->name('admin.remote');
    Route::get('/admin/remote/search', [WebClientController::class, 'searchPeers'])->middleware('permission:devices.view')->name('admin.remote.search');
    Route::get('/admin/remote/frame', [WebClientController::class, 'remoteFrame'])->middleware('permission:devices.view')->name('admin.remote.frame');
    Route::get('/admin/devices/{device}/connect', [WebClientController::class, 'show'])->middleware('permission:devices.view')->name('admin.devices.connect');
    Route::get('/admin/devices/{device}/connect/frame', [WebClientController::class, 'frame'])->middleware('permission:devices.view')->name('admin.devices.connect.frame');
    Route::get('/admin/devices/{device}/edit', [DeviceController::class, 'edit'])->middleware('permission:devices.view')->name('admin.devices.edit');
    Route::put('/admin/devices/{device}', [DeviceController::class, 'update'])->middleware('permission:devices.edit')->name('admin.devices.update');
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
    Route::put('/admin/strategies/{strategy}', [StrategyController::class, 'update'])->middleware('permission:strategies.edit')->name('admin.strategies.update');
    Route::post('/admin/strategies/{strategy}/assignments', [StrategyController::class, 'storeAssignment'])->middleware('permission:strategies.edit')->name('admin.strategies.assignments.store');
    Route::delete('/admin/strategies/assignments/{assignment}', [StrategyController::class, 'destroyAssignment'])->middleware('permission:strategies.edit')->name('admin.strategies.assignments.destroy');
    Route::delete('/admin/strategies/{strategy}', [StrategyController::class, 'destroy'])->middleware('permission:strategies.edit')->name('admin.strategies.destroy');

    // Live sessions (active connections) + force-disconnect
    Route::get('/admin/sessions', [SessionController::class, 'index'])->middleware('permission:sessions.view')->name('admin.sessions.index');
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
});
