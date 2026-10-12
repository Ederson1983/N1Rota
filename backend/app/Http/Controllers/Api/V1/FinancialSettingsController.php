<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\FinancialSettings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\MonthPeriodRequest;
use App\Http\Requests\Finance\SaveFinancialSettingsRequest;
use App\Http\Resources\FinancialSettingsResource;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Parâmetros da Régua do Dia, por perfil e competência. Gravar um mês cria
 * (ou substitui) apenas a versão daquele mês; meses anteriores mantêm seus
 * parâmetros (doc. mestre §10.4).
 */
final class FinancialSettingsController extends Controller
{
    public function show(MonthPeriodRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('view', $profile);

        $settings = FinancialSettings::effectiveFor($profile, $request->period());

        return response()->json([
            'data' => $settings === null ? null : FinancialSettingsResource::make($settings),
        ]);
    }

    public function update(SaveFinancialSettingsRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('configure', $profile);

        $settings = FinancialSettings::forMonth($profile, $request->period());
        $settings->fill($request->settingsAttributes());
        $settings->updated_by = $request->user()->getKey();
        $settings->save();

        // Upsert idempotente: 200 mesmo quando a versão do mês é criada.
        return FinancialSettingsResource::make($settings)->response()->setStatusCode(Response::HTTP_OK);
    }
}
