<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Vehicle\Models\Vehicle;
use App\Domain\Vehicle\VehicleCosts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicle\SaveVehicleRequest;
use Illuminate\Http\JsonResponse;

/** Veículo e depreciação (M10), exclusivo do perfil de carro próprio. */
final class VehicleController extends Controller
{
    public function show(DriverProfile $profile): JsonResponse
    {
        $this->authorize('manageOwnedVehicle', $profile);

        return response()->json(['data' => $this->present($this->current($profile))]);
    }

    public function update(SaveVehicleRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('manageOwnedVehicle', $profile);

        $vehicle = $this->current($profile) ?? new Vehicle;
        $vehicle->profile_id = $profile->getKey();
        $vehicle->fill($request->vehicleAttributes());
        $vehicle->updated_by = $request->user()->getKey();
        $vehicle->save();

        return response()->json(['data' => $this->present($vehicle)]);
    }

    private function current(DriverProfile $profile): ?Vehicle
    {
        return Vehicle::query()->where('profile_id', $profile->getKey())->first();
    }

    /** @return array<string, mixed> */
    private function present(?Vehicle $vehicle): array
    {
        return [
            'default_depreciation_km' => Vehicle::DEFAULT_DEPRECIATION_KM,
            'vehicle' => $vehicle === null ? null : [
                'display_name' => $vehicle->display_name,
                'model_year' => $vehicle->model_year,
                'acquisition_value' => $vehicle->acquisition_value,
                'residual_value' => $vehicle->residual_value,
                'depreciation_km' => $vehicle->depreciation_km,
                'current_odometer_km' => $vehicle->current_odometer_km,
                'monthly_km' => $vehicle->monthly_km,
                'ipva_monthly' => $vehicle->ipva_monthly,
                'insurance_monthly' => $vehicle->insurance_monthly,
                'financing_monthly' => $vehicle->financing_monthly,
                'fuel_monthly' => $vehicle->fuel_monthly,
            ],
            'costs' => $vehicle === null ? null : VehicleCosts::owner($vehicle),
        ];
    }
}
