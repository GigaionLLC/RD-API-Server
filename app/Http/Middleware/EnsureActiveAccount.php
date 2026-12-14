<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate the self-service area on a signed-in account that is actually allowed to act.
 *
 * `EnsureAdmin` performs this check for the console, but `/me` deliberately does not require
 * console access — an ordinary RustDesk client account reaches it. Without this middleware a
 * session that predates the account being disabled or marked unverified would keep listing
 * devices, revoking tokens and editing address books.
 */
final class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user instanceof User || ! $user->isActive()) {
            Auth::logout();

            return redirect()->route('admin.login')
                ->withErrors(['username' => 'This account cannot sign in. Ask an administrator to check its status.']);
        }

        return $next($request);
    }
}
