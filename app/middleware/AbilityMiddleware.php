<?php

namespace App\Middleware;

use App\Core\Auth;
use App\Core\Exceptions\HttpException;
use App\Core\Request;

/**
 * RBAC & Token Scope Authorization Middleware.
 *
 * Route usage:
 *   ->middleware(['auth', 'role:admin,manager'])
 *   ->middleware(['auth', 'ability:products:write'])
 */
class AbilityMiddleware
{
    public function handle(Request $request, callable $next, string $mode = 'ability', string ...$required): mixed
    {
        $guard = $request->wantsJson() ? 'api' : 'web';
        $user = Auth::guard($guard)->user();

        if (!$user) {
            throw new HttpException(401, 'Unauthenticated. Please provide a valid Bearer token.', ['WWW-Authenticate' => 'Bearer'], null, null, 'UNAUTHORIZED');
        }

        if (empty($required)) {
            return $next($request);
        }

        $userArr = is_array($user) ? $user : (array) $user;

        if ($mode === 'role') {
            $roles = [];
            if (isset($userArr['role']) && is_string($userArr['role'])) {
                $roles[] = strtolower($userArr['role']);
            }
            if (isset($userArr['roles']) && is_array($userArr['roles'])) {
                foreach ($userArr['roles'] as $r) {
                    $roles[] = strtolower((string) $r);
                }
            }

            $allowed = array_map('strtolower', $required);
            $matched = !empty(array_intersect($roles, $allowed));
            if (!$matched) {
                throw new HttpException(
                    403,
                    'Forbidden. Required role: ' . implode(' or ', $required) . '.',
                    [],
                    null,
                    null,
                    'INSUFFICIENT_ROLE'
                );
            }
        } else {
            $abilities = [];
            foreach (['abilities', 'scopes', 'permissions'] as $claimKey) {
                if (isset($userArr[$claimKey]) && is_array($userArr[$claimKey])) {
                    $abilities = array_merge($abilities, $userArr[$claimKey]);
                } elseif (isset($userArr[$claimKey]) && is_string($userArr[$claimKey])) {
                    $abilities = array_merge($abilities, preg_split('/[\s,]+/', $userArr[$claimKey]) ?: []);
                }
            }

            $abilities = array_unique(array_filter(array_map('strval', $abilities)));
            $hasWildcard = in_array('*', $abilities, true);

            if (!$hasWildcard) {
                foreach ($required as $need) {
                    if (!in_array($need, $abilities, true)) {
                        throw new HttpException(
                            403,
                            "Forbidden. Missing required ability [{$need}].",
                            [],
                            null,
                            null,
                            'INSUFFICIENT_ABILITY'
                        );
                    }
                }
            }
        }

        return $next($request);
    }
}
