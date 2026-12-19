<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateSyncService
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('pos.sync_token');
        $provided = (string) $request->bearerToken();

        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json(['message' => 'Sync service authentication failed.'], 401);
        }

        return $next($request);
    }
}
