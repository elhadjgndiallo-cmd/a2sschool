<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
        if (!auth()->check()) {
            return redirect()->route('login');
        }

        $user = auth()->user();

        if ($user->isSuperAdmin() && (in_array('admin', $roles, true) || in_array('personnel_admin', $roles, true) || in_array('super_admin', $roles, true))) {
            return $next($request);
        }

        $autorise = false;
        foreach ($roles as $role) {
            if ($user->hasRole($role)) {
                $autorise = true;
                break;
            }
        }

        if (!$autorise) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        return $next($request);
    }
}
