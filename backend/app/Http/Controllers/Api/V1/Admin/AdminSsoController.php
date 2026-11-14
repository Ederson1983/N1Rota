<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\Federation\StaffFederation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Acesso da equipe pela Nissitech Central (IAM-01). start e callback são navegações de página
 * (rotas web, sessão do painel); pending e link são chamadas do SPA para a confirmação única da
 * conta local de uma identidade ainda sem vínculo.
 */
final class AdminSsoController extends Controller
{
    public function __construct(private readonly StaffFederation $federation) {}

    public function status(): JsonResponse
    {
        return response()->json(['data' => ['enabled' => StaffFederation::configured()]]);
    }

    public function start(Request $request): RedirectResponse
    {
        if (! StaffFederation::configured()) {
            return redirect('/admin?sso=not_configured');
        }

        return redirect()->away($this->federation->start($request, $request->query('destino') === null ? null : (string) $request->query('destino')));
    }

    public function callback(Request $request): RedirectResponse
    {
        return redirect($this->federation->callback($request));
    }

    public function pending(Request $request): JsonResponse
    {
        $pending = $this->federation->pending($request);

        return response()->json(['data' => $pending === null ? null : ['name' => $pending['name'] ?? null, 'expires_at' => date(DATE_ATOM, (int) $pending['expires_at'])]]);
    }

    public function link(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:254'], 'password' => ['required', 'string', 'max:128']]);

        return response()->json(['data' => ['destination' => $this->federation->link($request, $data['email'], $data['password'])]]);
    }
}
