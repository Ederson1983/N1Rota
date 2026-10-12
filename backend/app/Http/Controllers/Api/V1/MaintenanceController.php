<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Vehicle\Models\MaintenanceRecord;
use App\Domain\Vehicle\Models\Vehicle;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicle\SaveMaintenanceRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

/** Manutenção (M09), exclusiva do perfil de carro próprio, com alertas de revisão. */
final class MaintenanceController extends Controller
{
    /** Antecedência do alerta "revisão próxima". */
    private const ALERT_WINDOW_KM = '1000';

    private const HISTORY_LIMIT = 200;

    public function index(DriverProfile $profile): JsonResponse
    {
        $this->authorize('manageOwnedVehicle', $profile);

        $records = MaintenanceRecord::query()
            ->where('profile_id', $profile->getKey())
            ->orderByDesc('service_date')
            ->orderByDesc('created_at')
            ->limit(self::HISTORY_LIMIT)
            ->get();

        $odometer = $this->referenceOdometer($profile, $records);

        return response()->json(['data' => [
            'records' => $records->map(fn (MaintenanceRecord $record): array => $this->present($record))->all(),
            'reference_odometer_km' => $odometer,
            'alerts' => $this->alerts($records, $odometer),
            'total_cost' => Decimal::round(Decimal::add('0', ...$records->pluck('cost')->all())),
        ]]);
    }

    public function store(SaveMaintenanceRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('manageOwnedVehicle', $profile);

        $record = new MaintenanceRecord($request->maintenanceAttributes());
        $record->profile_id = $profile->getKey();
        $record->created_by = $request->user()->getKey();
        $record->save();

        return response()->json(['data' => $this->present($record)], HttpStatus::HTTP_CREATED);
    }

    public function update(SaveMaintenanceRequest $request, DriverProfile $profile, MaintenanceRecord $maintenanceRecord): JsonResponse
    {
        $this->authorize('manageOwnedVehicle', $profile);
        $this->authorize('update', $maintenanceRecord);

        $maintenanceRecord->fill($request->maintenanceAttributes());
        $maintenanceRecord->updated_by = $request->user()->getKey();
        $maintenanceRecord->save();

        return response()->json(['data' => $this->present($maintenanceRecord)]);
    }

    public function destroy(Request $request, DriverProfile $profile, MaintenanceRecord $maintenanceRecord): Response
    {
        $this->authorize('manageOwnedVehicle', $profile);
        $this->authorize('delete', $maintenanceRecord);

        DB::transaction(function () use ($request, $maintenanceRecord): void {
            $maintenanceRecord->updated_by = $request->user()->getKey();
            $maintenanceRecord->save();
            $maintenanceRecord->delete();
        });

        return response()->noContent();
    }

    /** Km de referência: o maior entre o km atual do veículo e o dos registros. */
    private function referenceOdometer(DriverProfile $profile, Collection $records): ?string
    {
        $candidates = $records->pluck('odometer_km')->filter()->values();
        $vehicleKm = Vehicle::query()->where('profile_id', $profile->getKey())->value('current_odometer_km');

        if ($vehicleKm !== null && ! Decimal::isZero((string) $vehicleKm)) {
            $candidates->push((string) $vehicleKm);
        }

        return $candidates->reduce(
            fn (?string $max, string $km): string => $max === null || Decimal::compare($km, $max) > 0 ? $km : $max,
        );
    }

    /**
     * Última revisão programada de cada tipo: "overdue" (km atingido) ou
     * "soon" (faltam até ALERT_WINDOW_KM).
     *
     * @return list<array<string, mixed>>
     */
    private function alerts(Collection $records, ?string $odometer): array
    {
        if ($odometer === null) {
            return [];
        }

        return $records
            ->filter(fn (MaintenanceRecord $record): bool => $record->next_service_km !== null)
            ->groupBy(fn (MaintenanceRecord $record): string => $record->service_type->value)
            ->map(fn (Collection $group): MaintenanceRecord => $group->first())
            ->map(function (MaintenanceRecord $record) use ($odometer): ?array {
                $remaining = Decimal::sub($record->next_service_km, $odometer);
                $status = match (true) {
                    Decimal::compare($remaining, '0') <= 0 => 'overdue',
                    Decimal::compare($remaining, self::ALERT_WINDOW_KM) <= 0 => 'soon',
                    default => null,
                };

                return $status === null ? null : [
                    'service_type' => $record->service_type->value,
                    'next_service_km' => $record->next_service_km,
                    'remaining_km' => Decimal::round($remaining, 1),
                    'status' => $status,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function present(MaintenanceRecord $record): array
    {
        return [
            'id' => $record->id,
            'service_date' => $record->service_date->toDateString(),
            'service_type' => $record->service_type->value,
            'description' => $record->description,
            'odometer_km' => $record->odometer_km,
            'cost' => $record->cost,
            'next_service_km' => $record->next_service_km,
            'workshop' => $record->workshop,
        ];
    }
}
