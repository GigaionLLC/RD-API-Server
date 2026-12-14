<?php

namespace App\Support;

use App\Services\ServerKeyService;
use Illuminate\Http\Request;

/**
 * This deployment's four RustDesk connection values, as an install surface should show them.
 *
 * Three places hand these values to a person: the admin "Install & connect" generator, the
 * signed-in install page (`/me/install`) and a public share link (`/s/<token>`). They must agree
 * — a config string copied from one page has to be accepted by a client configured from another
 * — so the derivation lives here once instead of in each controller.
 *
 * Two decisions are made here rather than at each call site:
 *
 * - **Ports are stripped.** The client supplies the standard hbbs/hbbr ports itself, and an ID
 *   server written as `host:21116` would be dialled as a different host name.
 * - **Obvious loopback placeholders are dropped.** `RUSTDESK_ID_SERVER` defaults to
 *   `127.0.0.1:21116`, which is the right default for the client API on the same machine and the
 *   wrong value to hand a person installing on their laptop. The API server falls back to the
 *   address the console is being browsed on, which is how an operator reaches it anyway.
 */
final class ServerConnectionDefaults
{
    /**
     * @return array{host: string, relay: string, api: string, key: string}
     */
    public static function for(Request $request): array
    {
        // The config string uses the bare host; the client supplies the standard hbbs ports.
        $strip = static fn (string $h): string => (string) preg_replace('/:(21116|21117)$/', '', trim($h));

        // Always the public half. This is the path that hands the key to every client, so
        // it is the one place a private key must never reach — see ServerKeyService.
        $key = app(ServerKeyService::class)->publicKey();

        $host = $strip((string) config('rustdesk.id_server', ''));
        $relay = $strip((string) config('rustdesk.relay_server', ''));
        $api = trim((string) config('rustdesk.api_server', ''));

        // Don't pre-fill the obvious loopback placeholders.
        if (str_starts_with($host, '127.0.0.1') || str_starts_with($host, 'localhost')) {
            $host = '';
        }
        if (str_starts_with($relay, '127.0.0.1') || str_starts_with($relay, 'localhost')) {
            $relay = '';
        }
        if ($api === '' || str_starts_with($api, 'http://127.0.0.1') || str_starts_with($api, 'http://localhost')) {
            $api = $request->getSchemeAndHttpHost();
        }

        return ['host' => $host, 'relay' => $relay, 'api' => $api, 'key' => $key];
    }
}
