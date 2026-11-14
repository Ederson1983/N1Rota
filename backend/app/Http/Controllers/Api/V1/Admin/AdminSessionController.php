<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\Enums\AdminPermission;
use App\Domain\Admin\Federation\StaffFederation;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceIdleTimeout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Login da equipe Nissitech no painel (guard "admin", sessão por cookie). */
final class AdminSessionController extends Controller
{
    public function store(Request $request, AdminAudit $audit): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:128'],
        ]);
        $credentials['email'] = mb_strtolower(trim($credentials['email']));

        $authenticated = Auth::guard('admin')->attemptWhen(
            $credentials,
            fn (AdminUser $admin): bool => $admin->isActive(),
        );

        if (! $authenticated) {
            $audit->record(null, 'admin.login_failed', details: ['email' => $credentials['email']]);

            throw ValidationException::withMessages(['email' => 'E-mail ou senha incorretos.']);
        }

        $request->session()->regenerate();
        // Login por senha local: nenhuma entrada federada anterior permanece nesta sessão.
        $request->session()->forget(StaffFederation::SESSION);
        EnforceIdleTimeout::touch($request, 'admin');
        /** @var AdminUser $admin */
        $admin = Auth::guard('admin')->user();
        $admin->forceFill(['last_login_at' => now()])->save();
        $audit->record($admin, 'admin.login');

        return response()->json(['data' => $this->payload($admin, $request)]);
    }

    public function show(Request $request): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->user('admin');

        return response()->json(['data' => $this->payload($admin, $request)]);
    }

    public function destroy(Request $request, AdminAudit $audit): Response
    {
        $audit->record($request->user('admin'), 'admin.logout');
        // Sair do painel encerra também a entrada federada desta sessão (a da Central continua).
        if (($f = StaffFederation::current($request)) !== null) {
            DB::table('core.staff_federated_sessions')->where('federation_id', $f['federation_id'])->whereNull('ended_at')->update(['ended_at' => now(), 'end_reason' => 'product_logout']);
            $request->session()->forget(StaffFederation::SESSION);
        }
        Auth::guard('admin')->logout();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function payload(AdminUser $admin, Request $request): array
    {
        $permissions = StaffFederation::permissions($request, $admin);
        $federation = StaffFederation::current($request);

        return [
            'id' => $admin->id,
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => $admin->role->value,
            'role_label' => $admin->role->label(),
            'can_manage_accounts' => in_array(AdminPermission::ManageAccounts, $permissions, true),
            // O painel mostra ou esconde ações; a autorização é sempre conferida no servidor.
            'permissions' => array_map(fn ($permission) => $permission->value, $permissions),
            // Entrada pela Nissitech Central: quem é na Central e quando a concessão foi conferida.
            'federated' => $federation === null ? null : ['central_name' => $federation['name'] ?? null, 'grant_version' => $federation['grant_version'], 'verified_at' => date(DATE_ATOM, (int) $federation['verified_at'])],
            // Com o provedor simulado ativo, os indicadores abrem nos dados simulados.
            'simulated_by_default' => app(GatewayRegistry::class)->current()?->isSimulated() ?? false,
        ];
    }
}
