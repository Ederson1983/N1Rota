<?php

namespace App\Console\Commands;

use App\Domain\Billing\Actions\RequestCancellation;
use App\Domain\Billing\Actions\StartSubscription;
use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Simulation\SimulatedProviderEvents;
use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Identity\Actions\RegisterDriver;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\Scopes\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SOMENTE desenvolvimento/testes: cria clientes FICTÍCIOS com assinaturas
 * do provedor SIMULADO em situações comerciais variadas, para homologar o
 * painel (MRR, churn, financeiro, assinaturas). Cada situação é produzida
 * pelo caminho real (contratação + webhooks simulados assinados), com datas
 * retroativas. Nenhum dinheiro é movimentado.
 *
 * Idempotente: cenário já existente é mantido. --reset apaga apenas os
 * clientes fictícios deste comando (e-mails @cenarios.n1rota.local).
 */
final class SeedLocalScenarios extends Command
{
    public const DOMAIN = 'cenarios.n1rota.local';

    protected $signature = 'n1rota:dev:scenarios {--reset : Remove os clientes fictícios criados por este comando}';

    protected $description = 'Cria clientes e assinaturas FICTÍCIOS (provedor simulado) para homologar o painel — só local/testing';

    /** @var array<string, string> slug => descrição */
    private const SCENARIOS = [
        'ativo' => 'Ativa há 4 meses, com renovações',
        'pendente' => 'Aguardando o primeiro pagamento',
        'aprovado' => 'Pagamento aprovado este mês',
        'recusado' => 'Primeiro pagamento recusado',
        'cancelado' => 'Cancelada no mês passado',
        'renovado' => 'Renovada neste mês',
        'inadimplente' => 'Renovação recusada (pagamento pendente)',
        'novo' => 'Contratou hoje',
        'reativado' => 'Cancelou e voltou a assinar',
        'troca-de-plano' => 'Trocou o mensal pelo anual',
        'estorno' => 'Estorno do último pagamento',
        'cancelamento-agendado' => 'Pediu cancelamento; acesso até o fim do período',
    ];

    public function handle(
        GatewayRegistry $gateways,
        SimulatedProviderEvents $events,
        TenantTransaction $tenantTransaction,
        RegisterDriver $register,
        StartSubscription $start,
        RequestCancellation $cancel,
    ): int {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Cenários fictícios só existem em desenvolvimento e testes. Nada foi feito.');

            return self::FAILURE;
        }

        if ($this->option('reset')) {
            $removed = $this->reset();
            $this->info("Clientes fictícios removidos: {$removed}.");

            return self::SUCCESS;
        }

        if (! $gateways->current() instanceof SimulatedGateway || ! $events->available()) {
            $this->error('Configure N1ROTA_BILLING_GATEWAY=simulated e o segredo do webhook simulado.');

            return self::FAILURE;
        }

        [$monthly, $yearly] = $this->plans();
        $now = CarbonImmutable::now();

        foreach (self::SCENARIOS as $slug => $description) {
            $email = "{$slug}@".self::DOMAIN;
            if (User::query()->where('email', $email)->exists()) {
                $this->line("= {$slug}: já existe");

                continue;
            }

            $context = new ScenarioContext($register, $start, $cancel, $events, $tenantTransaction, $monthly, $email, 'Cliente fictício '.Str::title(str_replace('-', ' ', $slug)));

            try {
                $this->build($slug, $context, $now, $yearly);
            } finally {
                Carbon::setTestNow();
                CarbonImmutable::setTestNow();
            }

            $this->info("+ {$slug}: {$description}");
        }

        $this->line('[SIMULAÇÃO] Nenhum pagamento real foi feito. Senha dos clientes fictícios: não definida (acesso só pelo painel).');

        return self::SUCCESS;
    }

    private function build(string $slug, ScenarioContext $c, CarbonImmutable $now, Plan $yearly): void
    {
        match ($slug) {
            'ativo' => $c->at($now->subMonths(4))->subscribe()->pay()
                ->at($now->subMonths(3))->pay()->at($now->subMonths(2))->pay()->at($now->subMonth())->pay(),
            'pendente' => $c->at($now->subDays(3))->subscribe(),
            'aprovado' => $c->at($now->subDays(6))->subscribe()->pay(),
            'recusado' => $c->at($now->subDays(5))->subscribe()->event(ProviderEventType::PaymentFailed),
            'cancelado' => $c->at($now->subMonths(3))->subscribe()->pay()->at($now->subMonths(2))->pay()
                ->at($now->subMonth()->subDays(3))->cancelNow(),
            'renovado' => $c->at($now->subMonths(2))->subscribe()->pay()->at($now->subMonth())->pay()->at($now->subDays(1))->pay(),
            'inadimplente' => $c->at($now->subMonths(2))->subscribe()->pay()->at($now->subMonth())->pay()
                ->at($now->subDays(2))->event(ProviderEventType::PaymentFailed),
            'novo' => $c->at($now->subMinutes(30))->subscribe()->pay(),
            'reativado' => $c->at($now->subMonths(4))->subscribe()->pay()->at($now->subMonths(3))->cancelNow()
                ->at($now->subDays(10))->subscribe()->pay(),
            'troca-de-plano' => $c->at($now->subMonths(3))->subscribe()->pay()->at($now->subMonths(2))->pay()
                ->at($now->subDays(12))->cancelNow()->usePlan($yearly)->subscribe()->pay(),
            'estorno' => $c->at($now->subMonths(2))->subscribe()->pay()->at($now->subDays(8))->pay()
                ->at($now->subDays(7))->event(ProviderEventType::PaymentRefunded),
            'cancelamento-agendado' => $c->at($now->subMonths(2))->subscribe()->pay()->at($now->subDays(9))->pay()
                ->at($now->subDays(2))->requestCancellation(),
        };
    }

    /** @return array{0: Plan, 1: Plan} planos fictícios (preços de teste, nunca oferecidos fora de local/testing) */
    private function plans(): array
    {
        $owner = DB::connection(config('n1rota.database.migrations_connection'));
        foreach ([['cenario-mensal', 'Plano fictício mensal', '29.90', 'month'], ['cenario-anual', 'Plano fictício anual', '299.00', 'year']] as [$code, $name, $price, $interval]) {
            $owner->statement(
                "insert into billing.plans (id, code, name, description, price_amount, currency, billing_interval, status, is_test, created_at, updated_at)
                 values (gen_random_uuid(), ?, ?, 'Plano de teste dos cenários locais (simulado).', ?, 'BRL', ?, 'retired', true, now(), now())
                 on conflict (code) do nothing",
                [$code, $name, $price, $interval],
            );
        }

        return [Plan::query()->where('code', 'cenario-mensal')->sole(), Plan::query()->where('code', 'cenario-anual')->sole()];
    }

    /** Remove só os clientes fictícios (conexão de migrations, ambiente local/testing). */
    private function reset(): int
    {
        $owner = DB::connection(config('n1rota.database.migrations_connection'));
        $users = $owner->table('core.users')->where('email', 'like', '%@'.self::DOMAIN)->pluck('id')->all();
        if ($users === []) {
            return 0;
        }
        $tenants = $owner->table('core.tenant_memberships')->whereIn('user_id', $users)->pluck('tenant_id')->all();
        $subscriptions = $owner->table('billing.subscriptions')->whereIn('tenant_id', $tenants)->pluck('id')->all();

        $owner->transaction(function () use ($owner, $users, $tenants, $subscriptions): void {
            // Histórico é somente inclusão para a aplicação; aqui apagamos dados fictícios locais.
            $owner->statement('set local session_replication_role = replica');
            $owner->table('billing.payment_events')->whereIn('subscription_id', $subscriptions)->delete();
            $owner->table('core.admin_notes')->whereIn('target_id', [...$users, ...$subscriptions])->delete();
            $owner->table('legal.acceptances')->whereIn('user_id', $users)->delete();
            $owner->table('core.privacy_requests')->whereIn('user_id', $users)->delete();

            $tables = $owner->select("select table_schema || '.' || table_name as name from information_schema.columns
                where column_name = 'tenant_id' and table_schema in ('finance', 'vehicle', 'billing', 'sales') group by 1");
            foreach ($tables as $table) {
                $owner->table($table->name)->whereIn('tenant_id', $tenants)->delete();
            }

            $owner->table('core.tenant_memberships')->whereIn('user_id', $users)->delete();
            $owner->table('core.tenants')->whereIn('id', $tenants)->delete();
            $owner->table('core.users')->whereIn('id', $users)->delete();
        });

        return count($users);
    }
}

/** Passo a passo de um cenário, com o relógio da aplicação posicionado em cada data. */
final class ScenarioContext
{
    private ?User $user = null;

    private ?Tenant $tenant = null;

    private ?TenantMembership $membership = null;

    private ?Subscription $subscription = null;

    public function __construct(
        private readonly RegisterDriver $register,
        private readonly StartSubscription $start,
        private readonly RequestCancellation $cancel,
        private readonly SimulatedProviderEvents $events,
        private readonly TenantTransaction $tenantTransaction,
        private Plan $plan,
        private readonly string $email,
        private readonly string $name,
    ) {}

    public function at(CarbonImmutable $moment): self
    {
        Carbon::setTestNow($moment);
        CarbonImmutable::setTestNow($moment);

        return $this;
    }

    public function usePlan(Plan $plan): self
    {
        $this->plan = $plan;

        return $this;
    }

    public function subscribe(): self
    {
        if ($this->user === null) {
            // Senha aleatória descartada: clientes fictícios não entram no app.
            $this->user = $this->register->handle($this->name, $this->email, Str::password(32), ProfileType::Owner);
            $this->user->markEmailAsVerified();
            $this->membership = TenantMembership::query()->where('user_id', $this->user->id)->sole();
            $this->tenant = Tenant::query()->findOrFail($this->membership->tenant_id);
        }

        $gateway = app(GatewayRegistry::class)->current();
        [$this->subscription] = $this->tenantTransaction->runAs($this->tenant, $this->membership, fn () => $this->start->handle($this->plan, $gateway));

        return $this;
    }

    public function pay(): self
    {
        return $this->event(ProviderEventType::PaymentSucceeded);
    }

    public function event(ProviderEventType $type): self
    {
        // O provedor confirma alguns minutos depois da ação anterior.
        $this->at(CarbonImmutable::now()->addMinutes(3));
        $this->events->emit($this->fresh(), $type, ['occurred_at' => CarbonImmutable::now()]);

        return $this;
    }

    public function cancelNow(): self
    {
        $this->events->emit($this->fresh(), ProviderEventType::SubscriptionCanceled, ['occurred_at' => CarbonImmutable::now()]);

        return $this;
    }

    public function requestCancellation(): self
    {
        $this->tenantTransaction->run($this->tenant->id, fn () => $this->cancel->handle($this->fresh(), EventSource::User));

        return $this;
    }

    private function fresh(): Subscription
    {
        return $this->tenantTransaction->run($this->tenant->id, fn () => Subscription::withoutGlobalScope(TenantScope::class)
            ->with('plan')->whereKey($this->subscription->id)->firstOrFail());
    }
}
