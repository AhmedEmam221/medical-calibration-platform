<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends ApiController
{
    public function __construct(private AuditService $audit)
    {
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = User::where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw new ApiException('The provided email or password is incorrect.', 'INVALID_CREDENTIALS', 401);
        }

        if (! $user->is_active) {
            throw ApiException::forbidden('This account has been deactivated. Please contact an administrator.', 'ACCOUNT_DISABLED');
        }

        $deviceName = $validated['device_name'] ?? 'api-client';
        $token = $user->createToken($deviceName)->plainTextToken;

        $this->audit->log('auth.login', $user, [], ['device_name' => $deviceName], "{$user->name} signed in.", $user);

        return $this->respond([
            'user' => (new UserResource($user->load(['organization', 'branch'])))->resolve($request),
            'token' => $token,
            'token_type' => 'Bearer',
        ], 'Authenticated successfully.');
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $token = $user->currentAccessToken();

        // Sanctum::actingAs() uses a TransientToken which is not persisted and has no delete().
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return $this->respond(null, 'Signed out successfully.');
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load(['organization', 'branch']);

        return $this->respondResource(new UserResource($user), 'Current user retrieved.');
    }
}
