<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * In the NativePHP open-source desktop build, automatically sign in a single
 * local workspace user so users land directly on the Dashboard without a login
 * wall. Standard web requests (and web tests) remain unaffected.
 */
class AutoLoginDesktopUser
{
    public const LOCAL_EMAIL = 'local@jejaksa.app';

    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('nativephp-internal.running', false)) {
            return $next($request);
        }

        if (Auth::check() || $request->is('admin', 'admin/*', 'login', 'register')) {
            return $next($request);
        }

        if ($request->hasSession() && $request->session()->get('desktop_logged_out', false)) {
            return $next($request);
        }

        $user = User::query()->firstOrCreate(
            ['email' => self::LOCAL_EMAIL],
            [
                'name' => 'Pengguna Lokal',
                'password' => Hash::make(Str::random(32)),
                'email_verified_at' => now(),
            ],
        );

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        if (Role::query()->where('name', 'client')->exists() && ! $user->hasRole('client')) {
            $user->assignRole('client');
        }

        Auth::login($user, remember: true);

        return $next($request);
    }
}
