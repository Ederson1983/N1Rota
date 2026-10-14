<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Identificadores públicos das tags de anúncio para o navegador. Vazios
 * enquanto não configurados; mesmo configurados, o SPA só carrega as tags
 * com consentimento de publicidade. Nenhum token de servidor sai daqui.
 */
final class MarketingConfigController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $meta = config('n1rota.marketing.meta');
        $google = config('n1rota.marketing.google');

        return response()->json(['data' => [
            'meta_pixel_id' => $meta['pixel_id'] !== '' ? $meta['pixel_id'] : null,
            'google_ads_id' => $google['ads_id'] !== '' ? $google['ads_id'] : null,
            'google_lead_label' => $google['lead_label'] !== '' ? $google['lead_label'] : null,
            'google_checkout_label' => $google['checkout_label'] !== '' ? $google['checkout_label'] : null,
        ]]);
    }
}
