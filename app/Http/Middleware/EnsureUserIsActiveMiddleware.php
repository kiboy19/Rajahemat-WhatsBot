<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActiveMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null) {
            $isActive = (bool) User::query()->whereKey($user->id)->value('is_active');
            if (! $isActive) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($request->expectsJson()) {
                    return response()->json(['message' => 'Akun Anda telah dinonaktifkan.'], 403);
                }

                return redirect()->route('login')->withErrors([
                    'email' => 'Akun Anda sedang nonaktif. Hubungi pemilik sistem.',
                ]);
            }
        }

        return $next($request);
    }
}
