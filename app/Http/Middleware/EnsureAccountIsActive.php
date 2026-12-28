<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors([
                'login' => 'Your account is currently unavailable. Please contact your HR administrator for assistance.',
            ])->with('login_notice', 'unavailable');
        }

        if (! in_array($request->user()->role, User::VALID_ROLES, true)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors([
                'login' => 'Your account is currently unavailable. Please contact your HR administrator for assistance.',
            ])->with('login_notice', 'unavailable');
        }

        return $next($request);
    }
}
