<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\Queries\SalesFunnelReport;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Aquisição e conversão (painel Nissitech). Por padrão mostra só dados
 * reais; ?simulados=1 mostra as contratações do provedor simulado (testes).
 */
final class AdminFunnelController extends Controller
{
    private const WINDOWS = [7, 30, 90];

    public function __invoke(Request $request, SalesFunnelReport $report, GatewayRegistry $gateways): JsonResponse
    {
        $days = (int) $request->query('dias', '30');
        $days = in_array($days, self::WINDOWS, true) ? $days : 30;
        $simulated = $request->boolean('simulados');
        $gateway = $gateways->current();

        return response()->json(['data' => [
            'window_days' => $days,
            'simulated' => $simulated,
            'gateway' => $gateway === null ? null : ['name' => $gateway->name(), 'simulated' => $gateway->isSimulated()],
            'tracking' => [
                'meta_pixel' => config('n1rota.marketing.meta.pixel_id') !== '',
                'meta_capi' => config('n1rota.marketing.meta.capi_enabled') === true && config('n1rota.marketing.meta.capi_token') !== '',
                'google_tag' => config('n1rota.marketing.google.ads_id') !== '',
                'google_server_upload' => config('n1rota.marketing.google.server_upload_enabled') === true,
            ],
            ...$report->build(now()->subDays($days)->toImmutable(), $simulated),
        ]]);
    }
}
