<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;

class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if ($user && ! $user->is_active) {
            throw ApiException::forbidden('Your account has been deactivated.', 'ACCOUNT_DISABLED');
        }

        return $next($request);
    }
}
