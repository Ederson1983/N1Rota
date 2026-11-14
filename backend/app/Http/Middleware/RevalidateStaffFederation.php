<?php

namespace App\Http\Middleware;

use App\Domain\Admin\Federation\StaffFederation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sessão do painel aberta pela Nissitech Central: confere a concessão em até 60 s e antes de toda
 * ação sensível (métodos que alteram estado). Logout não depende da Central.
 */
final class RevalidateStaffFederation
{
    public function __construct(private readonly StaffFederation $federation) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! str_ends_with((string) $request->route()?->getName(), 'admin.logout')) {
            $this->federation->revalidate($request, ! $request->isMethodSafe());
        }

        return $next($request);
    }
}
