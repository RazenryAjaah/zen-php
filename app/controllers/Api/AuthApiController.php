<?php

namespace App\Controllers\Api;

use App\Core\ApiResponse;
use App\Core\Attributes\ApiDoc;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Controller;
use App\Core\Hash;
use App\Core\Request;
use App\Core\Response;
use App\Core\TokenAuth;
use App\Models\User;
use App\Requests\Auth\LoginRequest;
use App\Requests\Auth\RefreshTokenRequest;
use App\Requests\Auth\RegisterRequest;

/**
 * Production-Ready Stateless JWT Authentication API Controller.
 * Endpoints: /register, /login, /refresh, /logout, /me
 */
class AuthApiController extends Controller
{
    use ApiResponse;

    #[ApiDoc(
        summary: 'Register a new user and issue JWT access + refresh tokens',
        tag: 'Auth',
        responses: [201 => 'User registered with token pair', 422 => 'Validation error']
    )]
    public function register(RegisterRequest $request): Response
    {
        $data = $request->validated();

        $user = User::create([
            'name'     => trim((string) $data['name']),
            'email'    => strtolower(trim((string) $data['email'])),
            'password' => Hash::make((string) $data['password']),
        ]);

        $tokens = $this->issueTokenPair($user);

        return $this->sendCreated([
            'user'   => $user->toArray(),
            'tokens' => $tokens,
        ], 'User registered successfully');
    }

    #[ApiDoc(
        summary: 'Authenticate user with email & password and issue JWT token pair',
        tag: 'Auth',
        responses: [200 => 'Authenticated with token pair', 401 => 'Invalid credentials']
    )]
    public function login(LoginRequest $request): Response
    {
        $data = $request->validated();
        $email = strtolower(trim((string) $data['email']));

        $user = User::where('email', '=', $email)->first();
        if (!$user || !Hash::check((string) $data['password'], (string) $user->password)) {
            return $this->sendUnauthorized('Invalid email or password.', 'INVALID_CREDENTIALS');
        }

        $tokens = $this->issueTokenPair($user);

        return $this->sendSuccess([
            'user'   => $user->toArray(),
            'tokens' => $tokens,
        ], 'Authenticated successfully');
    }

    #[ApiDoc(
        summary: 'Rotate refresh token and obtain a fresh access + refresh token pair',
        tag: 'Auth',
        responses: [200 => 'Token pair rotated', 401 => 'Invalid or revoked refresh token']
    )]
    public function refresh(RefreshTokenRequest $request): Response
    {
        $data = $request->validated();
        $accessTtl = (int) Config::get('api.access_token_ttl', 3600);
        $refreshTtl = (int) Config::get('api.refresh_token_ttl', 2592000);

        $rotated = TokenAuth::refreshToken((string) $data['refresh_token'], $accessTtl, $refreshTtl);
        if ($rotated === false) {
            return $this->sendUnauthorized('Invalid, expired, or revoked refresh token.', 'INVALID_REFRESH_TOKEN');
        }

        return $this->sendSuccess(['tokens' => $rotated], 'Token refreshed successfully');
    }

    #[ApiDoc(
        summary: 'Revoke current Bearer access token (and optional refresh_token)',
        tag: 'Auth',
        security: 'BearerAuth',
        responses: [200 => 'Logged out and token revoked']
    )]
    public function logout(Request $request): Response
    {
        $bearer = $request->bearerToken() ?: TokenAuth::getBearerToken();
        if ($bearer) {
            TokenAuth::revokeToken($bearer);
        }

        $refresh = $request->input('refresh_token');
        if (is_string($refresh) && trim($refresh) !== '') {
            TokenAuth::revokeToken(trim($refresh));
        }

        Auth::guard('api')->logout();

        return $this->sendSuccess(null, 'Logged out successfully');
    }

    #[ApiDoc(
        summary: 'Retrieve authenticated user profile and active token claims',
        tag: 'Auth',
        security: 'BearerAuth',
        responses: [200 => 'Authenticated user profile', 401 => 'Unauthenticated']
    )]
    public function me(Request $request): Response
    {
        $tokenUser = Auth::guard('api')->user();
        if (!$tokenUser) {
            return $this->sendUnauthorized('Unauthenticated.', 'UNAUTHORIZED');
        }

        $userId = $tokenUser->id ?? $tokenUser->sub ?? null;
        $user = $userId ? User::find($userId) : null;

        return $this->sendSuccess([
            'user'   => $user ? $user->toArray() : [
                'id'    => $userId,
                'name'  => $tokenUser->name ?? null,
                'email' => $tokenUser->email ?? null,
            ],
            'claims' => [
                'role'      => $tokenUser->role ?? 'user',
                'abilities' => $tokenUser->abilities ?? ['*'],
                'exp'       => $tokenUser->exp ?? null,
            ],
        ], 'User profile retrieved successfully');
    }

    protected function issueTokenPair(User $user): array
    {
        $accessTtl = (int) Config::get('api.access_token_ttl', 3600);
        $refreshTtl = (int) Config::get('api.refresh_token_ttl', 2592000);

        $claims = [
            'name'      => $user->name,
            'email'     => $user->email,
            'role'      => $user->role ?? 'user',
            'abilities' => ['*'],
        ];

        return TokenAuth::generateTokenPair($user->id, $claims, $accessTtl, $refreshTtl);
    }
}
