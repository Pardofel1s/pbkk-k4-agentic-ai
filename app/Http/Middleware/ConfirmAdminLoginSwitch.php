<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ConfirmAdminLoginSwitch
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($request->routeIs('filament.admin.auth.login') && $user && $user->cannot('users.manage')) {
            return response()->view('admin.confirm-login-switch');
        }

        return $next($request);
    }
}
