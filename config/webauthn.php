<?php

/*
|--------------------------------------------------------------------------
| WebAuthn / passkeys
|--------------------------------------------------------------------------
|
| The relying party is derived from APP_URL so a passkey registered against a
| deployment is bound to that exact host and origin. Both are overridable for
| deployments behind a proxy that publishes a different external host.
|
*/

$appUrl = rtrim((string) env('APP_URL', 'http://localhost'), '/');
$appHost = (string) parse_url($appUrl, PHP_URL_HOST);

return [

    /*
    | Relying party ID: the registrable domain a credential is bound to. Browsers refuse a
    | passkey whose RP ID does not cover the page origin, so it must be the console's host.
    */
    'rp_id' => env('WEBAUTHN_RP_ID', $appHost !== '' ? $appHost : 'localhost'),

    /* Shown by the authenticator/browser when the account is created. */
    'rp_name' => env('WEBAUTHN_RP_NAME', 'RD-API-Server'),

    /*
    | Origins accepted in the client data. WebAuthn requires a secure context: HTTPS in
    | production, or http://localhost / http://127.0.0.1 in development. Comma-separate
    | several entries when the console is reachable under more than one name.
    */
    'allowed_origins' => array_values(array_filter(array_map(
        static fn (string $origin): string => trim($origin),
        explode(',', (string) env('WEBAUTHN_ALLOWED_ORIGINS', $appUrl)),
    ))),

    /* How long a started registration/authentication ceremony stays valid. */
    'challenge_ttl_seconds' => 300,

];
