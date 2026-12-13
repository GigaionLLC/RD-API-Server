<?php

namespace App\Http\Controllers;

use App\Services\InstallGuideService;
use App\Support\ServerConnectionDefaults;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed-in install page (`/me/install`): this deployment's four connection values and the
 * exact steps to point a freshly downloaded RustDesk client at them.
 *
 * Any signed-in account may open it. It shows the same content a public share link does — no
 * device, user, policy or audit data — so an administrator who is already signed in can use the
 * one page to install the client on their own machine.
 *
 * The operating system comes from the browser unless the visitor picked a tab. A tab is a
 * `?os=` link, so switching systems is one server-rendered page and works without JavaScript.
 */
class InstallPageController extends Controller
{
    public function show(Request $request, InstallGuideService $guide): Response
    {
        $requested = $request->query('os');

        $data = $guide->guide(
            ServerConnectionDefaults::for($request),
            is_string($requested) ? $requested : null,
            $request->userAgent(),
        );

        $response = response()->view('install.show', ['guide' => $data]);

        // The page is built for one person from this server's configuration; it must not be
        // replayed from a shared cache, and its URL must not travel as a referrer.
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
