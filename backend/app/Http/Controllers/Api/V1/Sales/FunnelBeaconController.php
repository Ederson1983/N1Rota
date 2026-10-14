<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Domain\Sales\Attribution;
use App\Domain\Sales\Enums\FunnelEvent;
use App\Domain\Sales\FunnelRecorder;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Contagem de visualizações da página de vendas, enviada pelo site
 * (navigator.sendBeacon) SOMENTE com consentimento de medição. Não grava IP,
 * cookie nem identificador do visitante: só página e UTMs saneadas.
 */
final class FunnelBeaconController extends Controller
{
    public function __invoke(Request $request, FunnelRecorder $funnel): Response
    {
        // sendBeacon envia text/plain (sem preflight); o corpo é JSON.
        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload) || ($payload['event'] ?? null) !== FunnelEvent::LandingView->value || ($payload['consent'] ?? null) !== 'analytics') {
            return response()->noContent(202);
        }

        $clean = Attribution::sanitize(is_array($payload['utm'] ?? null) ? $payload['utm'] : [], false);
        $path = Attribution::sanitize(['landing_path' => $payload['path'] ?? null], false)['landing_path'] ?? null;

        $funnel->record(FunnelEvent::LandingView, source: 'browser', path: $path, utm: $clean);

        return response()->noContent(202);
    }
}
