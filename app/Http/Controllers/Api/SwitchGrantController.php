<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SwitchGrantVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/switch-grant — RustDesk 1.5.0+ (docs/modernization/02-client-api-contract.md §9.1).
 *
 * Unauthenticated, like the other device-telemetry endpoints: the request proves itself with an
 * ed25519 signature over the body, verified against the device key stored at deploy. See
 * App\Services\SwitchGrantVerifier for the exact signed byte string and the answer contract.
 */
class SwitchGrantController extends Controller
{
    public function __construct(private readonly SwitchGrantVerifier $verifier) {}

    public function store(Request $request): JsonResponse
    {
        // `all()` on purpose: the Signed message is rebuilt from the raw strings the client posted,
        // so nothing here may be coerced or defaulted. Anything that is not a string is treated as
        // absent by the verifier, which answers without accepting.
        return response()->json($this->verifier->handle($request->all(), $request->ip()));
    }
}
