<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function session(Request $request): JsonResponse
    {
        $plainTextToken = $request->bearerToken() ?? $request->cookie('pos_session');
        $token = $plainTextToken
            ? ApiToken::with('user')->where('token_hash', hash('sha256', $plainTextToken))->first()
            : null;

        if (! $token || ($token->expires_at && $token->expires_at->isPast())) {
            return response()->json(['user' => null]);
        }

        return response()->json([
            'user' => $token->user->only(['id', 'name', 'email', 'role']),
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'Email atau password salah.'], 422);
        }

        $plainTextToken = Str::random(64);
        ApiToken::create([
            'user_id' => $user->id,
            'name' => 'web-client',
            'token_hash' => hash('sha256', $plainTextToken),
            'expires_at' => now()->addDays(30),
        ]);

        $cookie = cookie(
            'pos_session',
            $plainTextToken,
            60 * 24 * 30,
            '/',
            null,
            app()->environment('production'),
            true,
            false,
            'strict'
        );

        return response()->json([
            'user' => $user->only(['id', 'name', 'email', 'role']),
        ])->withCookie($cookie);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $request->user()->only(['id', 'name', 'email', 'role']),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $plainTextToken = $request->bearerToken() ?? $request->cookie('pos_session');
        ApiToken::where('token_hash', hash('sha256', (string) $plainTextToken))->delete();

        return response()->json(['message' => 'Logged out.'])
            ->withCookie(cookie()->forget('pos_session'));
    }
}
