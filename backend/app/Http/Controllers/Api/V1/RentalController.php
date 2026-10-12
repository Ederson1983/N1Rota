<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Vehicle\Models\RentalPayment;
use App\Domain\Vehicle\Models\RentalSettings;
use App\Domain\Vehicle\VehicleCosts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\MonthPeriodRequest;
use App\Http\Requests\Vehicle\SaveRentalPaymentRequest;
use App\Http\Requests\Vehicle\SaveRentalSettingsRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

/** Aluguel semanal (M08), exclusivo do perfil de carro alugado. */
final class RentalController extends Controller
{
    private const HISTORY_LIMIT = 52;

    public function show(MonthPeriodRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('manageRental', $profile);

        $period = $request->period();
        $settings = RentalSettings::effectiveFor($profile, $period);
        $payments = RentalPayment::query()
            ->where('profile_id', $profile->getKey())
            ->orderByDesc('period_start')
            ->limit(self::HISTORY_LIMIT)
            ->get();
        $monthPayments = $payments->filter(
            fn (RentalPayment $payment): bool => $payment->period_start->betweenIncluded($period->start, $period->end),
        );

        return response()->json(['data' => [
            'month' => $period->month(),
            'settings' => $settings === null ? null : [
                'effective_from' => $settings->effective_from->format('Y-m'),
                'weekly_amount' => $settings->weekly_amount,
                'workdays_per_week' => $settings->workdays_per_week,
                'daily_fuel_estimate' => $settings->daily_fuel_estimate,
                'other_monthly_costs' => $settings->other_monthly_costs,
            ],
            'estimate' => $settings === null ? null : VehicleCosts::rental($settings),
            'month_paid_total' => Decimal::round(Decimal::add('0', ...$monthPayments->pluck('amount')->all())),
            'month_payments_count' => $monthPayments->count(),
            'payments' => $payments->map(fn (RentalPayment $payment): array => $this->presentPayment($payment))->values()->all(),
        ]]);
    }

    public function saveSettings(SaveRentalSettingsRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('manageRental', $profile);

        $settings = RentalSettings::forMonth($profile, $request->period());
        $settings->fill($request->settingsAttributes());
        $settings->updated_by = $request->user()->getKey();
        $settings->save();

        return response()->json(['data' => VehicleCosts::rental($settings)], HttpStatus::HTTP_OK);
    }

    public function storePayment(SaveRentalPaymentRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('manageRental', $profile);

        $payment = new RentalPayment($request->paymentAttributes());
        $payment->profile_id = $profile->getKey();
        $payment->created_by = $request->user()->getKey();
        $payment->save();

        return response()->json(['data' => $this->presentPayment($payment)], HttpStatus::HTTP_CREATED);
    }

    public function destroyPayment(DriverProfile $profile, RentalPayment $rentalPayment): Response
    {
        $this->authorize('manageRental', $profile);
        $this->authorize('delete', $rentalPayment);

        $rentalPayment->delete();

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function presentPayment(RentalPayment $payment): array
    {
        return [
            'id' => $payment->id,
            'period_start' => $payment->period_start->toDateString(),
            'period_end' => $payment->period_end->toDateString(),
            'amount' => $payment->amount,
            'workdays' => $payment->workdays,
            // Rota Livre: custo/dia = valor pago ÷ dias trabalhados na semana.
            'cost_per_workday' => Decimal::round(Decimal::div($payment->amount, (string) $payment->workdays)),
            'paid_at' => $payment->paid_at->toDateString(),
        ];
    }
}
