<?php

namespace App\Http\Middleware;

use App\Domain\Admin\Models\AdminUser;
use App\Http\ApiProblem;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Administrador desativado perde a sessão na requisição seguinte. */
final class EnsureActiveAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $admin = Auth::guard('admin')->user();

        if ($admin instanceof AdminUser && ! $admin->isActive()) {
            Auth::guard('admin')->logout();
            $request->session()->regenerateToken();

            throw ApiProblem::sessionInvalid();
        }

        return $next($request);
    }
}
