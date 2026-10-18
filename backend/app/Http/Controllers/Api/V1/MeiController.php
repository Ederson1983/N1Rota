<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\FinancialSettingsLimits as Limits;
use App\Domain\Finance\Mei\MeiLimitStatus;
use App\Domain\Finance\Models\MeiAnnualLimit;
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
 * é informado pelo motorista POR ANO de referência: o sistema não fixa valores
 * legais. As faixas de alerta ficam em MeiLimitStatus.
 */
final class MeiController extends Controller
{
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

        $limit = MeiAnnualLimit::forYear($year);

        return response()->json(['data' => [
            'year' => $year,
            'annual_limit' => $limit?->annual_limit,
            'annual_limit_source' => $limit?->source,
            'records' => $records->map(fn (MeiRecord $record): array => $this->present($record))->all(),
            'summary' => $this->summary($records, $limit?->annual_limit),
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
            [
                'annual_limit' => ['present', 'nullable', 'decimal:0,2', 'gt:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT * 10],
                'year' => ['sometimes', 'integer', 'between:2000,2100'],
            ],
            [],
            ['annual_limit' => 'limite anual', 'year' => 'ano de referência'],
        );
        $year = (int) ($data['year'] ?? $tenant->today()->year);

        // Limite de UM ano; os demais anos não são alterados. Nulo remove o limite do ano.
        if ($data['annual_limit'] === null) {
            MeiAnnualLimit::query()->where('year', $year)->delete();

            return response()->json(['data' => ['year' => $year, 'annual_limit' => null]]);
        }

        $limit = MeiAnnualLimit::forYear($year) ?? new MeiAnnualLimit(['year' => $year]);
        $limit->fill([
            'annual_limit' => (string) $data['annual_limit'],
            'source' => 'user',
            'updated_by' => $request->user()->getKey(),
        ])->save();

        return response()->json(['data' => ['year' => $year, 'annual_limit' => $limit->annual_limit]]);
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
        $limitStatus = MeiLimitStatus::evaluate($revenue, $limit);

        return [
            'gross_revenue_total' => Decimal::round($revenue),
            'das_total' => Decimal::round(Decimal::add('0', ...$records->pluck('das_amount')->all())),
            'withholding_total' => Decimal::round(Decimal::add('0', ...$records->pluck('platform_withholding')->all())),
            'das_pending_count' => $records->filter(fn (MeiRecord $record): bool => ! Decimal::isZero($record->das_amount) && $record->das_paid_at === null)->count(),
            'limit_status' => $limitStatus['status'],
            'limit_used_percent' => $limitStatus['used_percent'],
            // Nunca negativo: com excesso, "restam" é zero e o excedente vem à parte.
            'limit_remaining' => $limitStatus['remaining'],
            'limit_excess' => $limitStatus['excess'],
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
