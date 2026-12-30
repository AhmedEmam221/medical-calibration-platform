<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;

class EnsureUserHasRole
{
    /**
     * Usage: ->middleware('role:admin,customer_service')
     */
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $user = $request->user();

        if (! $user) {
            throw new AuthenticationException();
        }

        if (! $user->is_active) {
            throw ApiException::forbidden('Your account has been deactivated.', 'ACCOUNT_DISABLED');
        }

        if (! empty($roles) && ! in_array($user->role, $roles, true)) {
            throw ApiException::forbidden('This action is not allowed for your role.', 'FORBIDDEN', [
                'required_roles' => $roles,
                'your_role' => $user->role,
            ]);
        }

        return $next($request);
    }
}
