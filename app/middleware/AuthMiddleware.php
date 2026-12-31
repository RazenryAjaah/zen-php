<?php

namespace App\Middleware;

use App\Core\Auth;
use App\Core\Exceptions\HttpException;
use App\Core\Request;
use App\Core\Response;

/**
 * Ready-to-use Authentication Middleware for both Web (session) and API (Bearer JWT) guards.
 */
class AuthMiddleware
{
    public function handle(?Request $request = null): void
    {
        $request = $request ?? Request::capture();
        $guard = $request->wantsJson() ? 'api' : 'web';
        $user = Auth::guard($guard)->user();

        if (!$user) {
            if ($request->wantsJson()) {
                throw new HttpException(
                    401,
                    'Unauthenticated. Please provide a valid Bearer token.',
                    ['WWW-Authenticate' => 'Bearer'],
                    null,
                    null,
                    'UNAUTHORIZED'
                );
            }

            Response::make()->redirect(route('login'));
        }

        $request->setAttribute('auth_user', $user);
    }
}
