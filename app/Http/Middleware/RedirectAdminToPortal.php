<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the Client area for clients: an admin who reaches it (both logins share one
 * session) is sent to the admin portal instead.
 */
class RedirectAdminToPortal
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->can('users.manage')) {
            return redirect('/admin');
        }

        return $next($request);
    }
}
