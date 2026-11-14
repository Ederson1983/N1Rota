<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\Federation\StaffFederation;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Privacy\RetentionPolicy;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequests;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Configurações em vigor (somente leitura): o que está ligado neste
 * ambiente e o que falta para operar de verdade. Nenhum segredo é exibido;
 * mudanças são feitas no ambiente do servidor.
 */
final class AdminSettingsController extends Controller
{
    use AdminRequests;

    public function __invoke(Request $request, GatewayRegistry $gateways): JsonResponse
    {
        $gateway = $gateways->current();
        $mailer = (string) config('mail.default');
        $host = (string) config("mail.mailers.{$mailer}.host", '');

        return response()->json(['data' => [
            'environment' => app()->environment(),
            'me' => [
                'name' => $this->admin($request)->name,
                'role' => $this->admin($request)->role->value,
                'role_label' => $this->admin($request)->role->label(),
                'permissions' => array_map(fn ($permission) => $permission->value, StaffFederation::permissions($request, $this->admin($request))),
            ],
            'billing' => [
                'gateway' => $gateway === null ? null : ['name' => $gateway->name(), 'simulated' => $gateway->isSimulated()],
                'enforced' => (bool) config('n1rota.billing.enforce'),
                'real_provider_integrated' => false,
            ],
            'mail' => [
                'driver' => $mailer,
                // Só indica o tipo de destino, nunca credenciais.
                'local_catcher' => in_array($host, ['127.0.0.1', 'localhost', 'mailpit'], true) || in_array($mailer, ['log', 'array'], true),
                'from_address' => (string) config('mail.from.address'),
                'support_email' => (string) config('n1rota.support_email'),
            ],
            'tracking' => [
                'meta_pixel' => config('n1rota.marketing.meta.pixel_id') !== '',
                'meta_capi' => config('n1rota.marketing.meta.capi_enabled') === true && config('n1rota.marketing.meta.capi_token') !== '',
                'google_tag' => config('n1rota.marketing.google.ads_id') !== '',
                'google_server_upload' => config('n1rota.marketing.google.server_upload_enabled') === true,
            ],
            'privacy' => [
                'erase_after_days' => config('n1rota.privacy.erase_after_days'),
                'auto_erase' => RetentionPolicy::autoEraseAllowed(),
                'retention' => RetentionPolicy::categories(),
            ],
            'team' => array_map(fn (object $row): array => [
                'name' => $row->name,
                'email' => $row->email,
                'role' => $row->role,
                'status' => $row->status,
                'last_login_at' => $row->last_login_at,
            ], DB::select('select name, email, role, status, last_login_at from core.admin_users order by name')),
        ]]);
    }
}
