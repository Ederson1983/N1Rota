<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\FinancialSettingsLimits as Limits;
use App\Domain\Finance\Models\MeiRecord;
use App\Domain\Finance\MonthPeriod;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveMeiRecordRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * MEI e impostos (M11), no nível do tenant (limite por CNPJ). O limite anual
 * é informado pelo motorista: o sistema não fixa valores legais.
 */
final class MeiController extends Controller
{
    /** Limiares de alerta do Rota Livre (% do limite anual). */
    private const WARNING_PERCENT = 75;

    private const CRITICAL_PERCENT = 90;

    public function __construct(private readonly TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $tenant = $this->context->tenant();
        $this->authorize('view', $tenant);

        $validated = $request->validate(['year' => ['sometimes', 'integer', 'between:2000,2100']]);
        $year = (int) ($validated['year'] ?? $tenant->today()->year);
        $records = MeiRecord::query()
            ->whereBetween('competence', ["{$year}-01-01", "{$year}-12-01"])
            ->orderBy('competence')
            ->get();

        return response()->json(['data' => [
            'year' => $year,
            'annual_limit' => $tenant->mei_annual_limit,
            'records' => $records->map(fn (MeiRecord $record): array => $this->present($record))->all(),
            'summary' => $this->summary($records, $tenant->mei_annual_limit),
        ]]);
    }

    public function saveRecord(SaveMeiRecordRequest $request, string $month): JsonResponse
    {
        $tenant = $this->context->tenant();
        $this->authorize('update', $tenant);

        $period = $this->period($month);
        $record = MeiRecord::query()->where('competence', $period->start->toDateString())->first() ?? new MeiRecord;
        $record->competence = $period->start;
        $record->fill($request->recordAttributes());
        $record->updated_by = $request->user()->getKey();
        $record->save();

        return response()->json(['data' => $this->present($record)]);
    }

    public function destroyRecord(string $month): Response
    {
        $this->authorize('update', $this->context->tenant());

        MeiRecord::query()->where('competence', $this->period($month)->start->toDateString())->delete();

        return response()->noContent();
    }

    public function saveLimit(Request $request): JsonResponse
    {
        $tenant = $this->context->tenant();
        $this->authorize('update', $tenant);

        $data = $request->validate(
            ['annual_limit' => ['present', 'nullable', 'decimal:0,2', 'gt:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT * 10]],
            [],
            ['annual_limit' => 'limite anual'],
        );
        $tenant->forceFill(['mei_annual_limit' => $data['annual_limit']])->save();

        return response()->json(['data' => ['annual_limit' => $tenant->mei_annual_limit]]);
    }

    private function period(string $month): MonthPeriod
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ValidationException::withMessages(['month' => 'Competência inválida (use AAAA-MM).']);
        }

        return MonthPeriod::fromString($month);
    }

    /** @return array<string, mixed> */
    private function summary(Collection $records, ?string $limit): array
    {
        $revenue = Decimal::add('0', ...$records->pluck('gross_revenue')->all());
        $percent = $limit === null ? null : (int) bcmul(Decimal::div($revenue, $limit), '100', 0);

        return [
            'gross_revenue_total' => Decimal::round($revenue),
            'das_total' => Decimal::round(Decimal::add('0', ...$records->pluck('das_amount')->all())),
            'withholding_total' => Decimal::round(Decimal::add('0', ...$records->pluck('platform_withholding')->all())),
            'das_pending_count' => $records->filter(fn (MeiRecord $record): bool => ! Decimal::isZero($record->das_amount) && $record->das_paid_at === null)->count(),
            'limit_used_percent' => $percent,
            'limit_remaining' => $limit === null ? null : Decimal::round(Decimal::sub($limit, $revenue)),
            'alert' => match (true) {
                $percent === null => null,
                $percent >= self::CRITICAL_PERCENT => 'critical',
                $percent >= self::WARNING_PERCENT => 'warning',
                default => null,
            },
        ];
    }

    /** @return array<string, mixed> */
    private function present(MeiRecord $record): array
    {
        return [
            'month' => $record->competence->format('Y-m'),
            'gross_revenue' => $record->gross_revenue,
            'das_amount' => $record->das_amount,
            'das_paid_at' => $record->das_paid_at?->toDateString(),
            'platform_withholding' => $record->platform_withholding,
            'net' => Decimal::round(Decimal::sub(Decimal::sub($record->gross_revenue, $record->das_amount), $record->platform_withholding)),
        ];
    }
}
