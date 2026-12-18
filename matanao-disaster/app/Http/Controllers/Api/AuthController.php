<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::once([...$credentials, 'status' => 'active'])) {
            return response()->json([
                'message' => 'Invalid credentials or inactive account.',
            ], 422);
        }

        $user = Auth::user()->load('role');
        $token = $user->createToken('api-token', expiresAt: now()->addDays(30))->plainTextToken;

        return response()->json([
            'message' => 'Authenticated.',
            'token' => $token,
            'user' => $this->userData($request),
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        return response()->json($this->userData($request));
    }

    private function userData(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $user->user_id,
            'name' => $user->full_name,
            'email' => $user->email,
            'role' => $user->role?->role_name,
        ];
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json([
            'message' => 'Logged out.',
        ]);
    }
}
