<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\Enums\AdminPermission;
use App\Domain\Billing\Enums\BillingInterval;
use App\Domain\Billing\Enums\PlanStatus;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Models\Plan;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequests;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Planos comerciais. Gravação só por funções do banco (admin.create_plan,
 * update_plan, set_plan_status): plano nasce rascunho, preço muda só em
 * rascunho e nunca depois de haver assinatura (sem mudança retroativa).
 * Planos de teste não existem em produção. O sistema não define preços:
 * quem publica informa e confirma o valor.
 */
final class AdminPlanController extends Controller
{
    use AdminRequests;

    public function index(): JsonResponse
    {
        $counts = collect(DB::select(
            "select plan_id, count(*) as total, count(*) filter (where status in ('active', 'past_due')) as paying,
                    count(*) filter (where status not in ('canceled', 'expired')) as open
               from admin.billing_subscriptions() group by plan_id",
        ))->keyBy('plan_id');
        $history = collect(DB::select(
            'select plan_id, price_amount, currency, billing_interval, valid_from, valid_to from billing.plan_prices order by valid_from',
        ))->groupBy('plan_id');

        return response()->json(['data' => Plan::query()->orderByRaw("case status when 'active' then 0 when 'draft' then 1 else 2 end")->orderBy('code')->get()
            ->map(fn (Plan $plan): array => [
                ...$this->payload($plan),
                'subscriptions' => [
                    'total' => (int) ($counts[$plan->id]->total ?? 0),
                    'open' => (int) ($counts[$plan->id]->open ?? 0),
                    'paying' => (int) ($counts[$plan->id]->paying ?? 0),
                ],
                // Cada valor do plano com início e fim de vigência (assinaturas guardam o preço contratado).
                'price_history' => $history->get($plan->id, collect())->map(fn (object $row): array => [
                    'price_amount' => $row->price_amount,
                    'currency' => $row->currency,
                    'billing_interval' => $row->billing_interval,
                    'valid_from' => CarbonImmutable::parse($row->valid_from)->toIso8601String(),
                    'valid_to' => $row->valid_to === null ? null : CarbonImmutable::parse($row->valid_to)->toIso8601String(),
                ])->values()->all(),
            ])->all(),
            'meta' => ['test_plans_allowed' => $this->testPlansAllowed()],
        ]);
    }

    public function store(Request $request, AdminAudit $audit): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManagePlans);
        $data = $request->validate([
            'code' => ['required', 'regex:/^[a-z0-9_-]{2,40}$/', Rule::unique(Plan::class, 'code')],
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'description' => ['nullable', 'string', 'max:500'],
            'price_amount' => ['required', 'decimal:0,2', 'min:0', 'max:9999999.99'],
            'billing_interval' => ['required', Rule::enum(BillingInterval::class)],
            'is_test' => ['boolean'],
        ], attributes: ['code' => 'código', 'name' => 'nome', 'price_amount' => 'preço', 'billing_interval' => 'periodicidade']);

        if (($data['is_test'] ?? false) && ! $this->testPlansAllowed()) {
            throw ValidationException::withMessages(['is_test' => 'Planos de teste não podem ser criados em produção.']);
        }

        $id = DB::scalar('select admin.create_plan(?, ?, ?, ?, ?, ?, ?)', [
            $data['code'], $data['name'], $data['description'] ?? null, $data['price_amount'], 'BRL',
            $data['billing_interval'], (bool) ($data['is_test'] ?? false),
        ]);
        $audit->record($admin, 'admin.plan_created', 'plan', $id, [
            'code' => $data['code'],
            'price_amount' => $data['price_amount'],
            'billing_interval' => $data['billing_interval'],
            'is_test' => (bool) ($data['is_test'] ?? false),
        ]);

        return response()->json(['data' => $this->payload(Plan::query()->findOrFail($id))], 201);
    }

    public function update(Request $request, Plan $plan, AdminAudit $audit): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManagePlans);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'description' => ['nullable', 'string', 'max:500'],
            'price_amount' => ['required', 'decimal:0,2', 'min:0', 'max:9999999.99'],
        ], attributes: ['name' => 'nome', 'price_amount' => 'preço']);

        $this->guarded(fn () => DB::statement('select admin.update_plan(?, ?, ?, ?)', [$plan->id, $data['name'], $data['description'] ?? null, $data['price_amount']]));
        $audit->record($admin, 'admin.plan_updated', 'plan', $plan->id, [
            'name' => $data['name'],
            'price_from' => $plan->price_amount,
            'price_to' => $data['price_amount'],
        ]);

        return response()->json(['data' => $this->payload($plan->refresh())]);
    }

    /** Publicar exige digitar o preço exibido: nada vai ao ar por engano. */
    public function updateStatus(Request $request, Plan $plan, AdminAudit $audit, GatewayRegistry $gateways): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManagePlans);
        $data = $request->validate([
            'status' => ['required', Rule::enum(PlanStatus::class)],
            'confirm_price' => ['nullable', 'string'],
        ]);
        $status = PlanStatus::from($data['status']);

        if ($status === PlanStatus::Active) {
            if ($plan->is_test && ! $this->testPlansAllowed()) {
                throw new ConflictHttpException('Planos de teste não podem ser publicados em produção.');
            }
            // Fora de desenvolvimento, plano pago só vai ao ar com provedor real configurado.
            $gateway = $gateways->current();
            if (! $this->testPlansAllowed() && ($gateway === null || $gateway->isSimulated())) {
                throw new ConflictHttpException('Publicação bloqueada: o pagamento online real ainda não está configurado neste ambiente.');
            }
            if (str_replace(',', '.', (string) ($data['confirm_price'] ?? '')) !== $plan->price_amount) {
                throw ValidationException::withMessages(['confirm_price' => 'Digite o preço exato do plano para confirmar a publicação.']);
            }
        }
        if ($status === PlanStatus::Draft && $plan->status !== PlanStatus::Draft) {
            throw new ConflictHttpException('Um plano publicado ou retirado não volta a rascunho.');
        }

        DB::statement('select admin.set_plan_status(?, ?)', [$plan->id, $status->value]);
        $audit->record($admin, 'admin.plan_status_changed', 'plan', $plan->id, ['from' => $plan->status->value, 'to' => $status->value]);

        return response()->json(['data' => $this->payload($plan->refresh())]);
    }

    private function testPlansAllowed(): bool
    {
        return (bool) config('n1rota.billing.development_catalog');
    }

    private function guarded(callable $statement): void
    {
        try {
            // Savepoint: a recusa do banco não invalida a transação externa.
            DB::transaction($statement);
        } catch (QueryException $exception) {
            // Só as recusas das nossas regras (RAISE EXCEPTION, SQLSTATE P0001) viram mensagem;
            // qualquer outro erro do banco segue como erro interno, sem expor detalhes.
            $message = $exception->getPrevious()?->getMessage() ?? $exception->getMessage();
            if ($exception->getCode() === 'P0001' && preg_match('/ERROR:\s+(.+?)(?:\n|CONTEXT|$)/', $message, $match) === 1) {
                throw new ConflictHttpException(trim($match[1]));
            }

            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function payload(Plan $plan): array
    {
        return [
            'id' => $plan->id,
            'code' => $plan->code,
            'name' => $plan->name,
            'description' => $plan->description,
            'price_amount' => $plan->price_amount,
            'currency' => $plan->currency,
            'billing_interval' => $plan->billing_interval->value,
            'status' => $plan->status->value,
            'is_test' => (bool) $plan->is_test,
            'created_at' => $plan->created_at?->toIso8601String(),
        ];
    }
}
