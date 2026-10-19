<?php

namespace Tests;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Identity\Actions\RegisterDriver;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\Scopes\TenantScope;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /** Origem do SPA autorizada em SANCTUM_STATEFUL_DOMAINS. */
    protected const SPA_ORIGIN = 'http://localhost:5173';

    /** Requisições como o SPA React (sessão + cookies stateful do Sanctum). */
    protected function fromSpa(): static
    {
        return $this->withHeaders([
            'Origin' => self::SPA_ORIGIN,
            'Referer' => self::SPA_ORIGIN.'/',
            'Accept' => 'application/json',
        ]);
    }

    private ?string $currentDriverId = null;

    /**
     * Requisições como o motorista informado. Ao trocar de motorista, inicia
     * sessão e guards novos: o Laravel compartilha a mesma sessão em memória
     * entre requisições de um teste, e dois motoristas reais nunca
     * compartilham a sessão (cada navegador tem o próprio cookie).
     */
    protected function actingAsDriver(User $user): static
    {
        // "Autenticado agora": reinicia o relógio de inatividade (testes que viajam no tempo).
        $this->app['session']->driver()->forget('n1rota.last_activity.web');

        if ($this->currentDriverId !== null && $this->currentDriverId !== $user->id) {
            $this->app['session']->driver()->flush();
            $this->app['auth']->forgetGuards();
        }

        $this->currentDriverId = $user->id;

        return $this->fromSpa()->actingAs($user, 'web');
    }

    /**
     * Cadastra um motorista pelo mesmo fluxo de produção. Por padrão o e-mail
     * já está confirmado (pré-requisito dos módulos financeiros).
     */
    protected function registerDriver(
        ProfileType $profileType = ProfileType::Owner,
        ?string $email = null,
        bool $verified = true,
    ): User {
        $user = app(RegisterDriver::class)->handle(
            name: fake()->name(),
            email: $email ?? fake()->unique()->safeEmail(),
            password: UserFactory::DEFAULT_PASSWORD,
            profileType: $profileType,
        );

        if ($verified) {
            $user->markEmailAsVerified();
        }

        return $user;
    }

    protected function tenantOf(User $user): Tenant
    {
        return TenantMembership::query()->where('user_id', $user->id)->sole()->tenant;
    }

    /**
     * Executa leituras/gravações de verificação sob o tenant do motorista,
     * também no PostgreSQL: a suíte usa a role de runtime, sujeita ao RLS.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function asTenantOf(User $user, callable $callback): mixed
    {
        return app(TenantTransaction::class)->run($this->tenantOf($user)->id, $callback);
    }

    /**
     * Sob o RLS não há visão global: a contagem é conferida tenant a tenant.
     *
     * @param  list<array{User, int}>  $expected  [motorista, linhas esperadas no tenant dele]
     */
    protected function assertRowsPerTenant(string $table, array $expected): void
    {
        foreach ($expected as [$user, $count]) {
            $this->asTenantOf($user, fn () => $this->assertDatabaseCount($table, $count));
        }
    }

    /**
     * Plano de teste ativo, criado pelas funções do painel dentro da
     * transação do teste (desfeito ao final, sem afetar outros testes).
     */
    protected function activeTestPlan(string $code, string $price, string $interval = 'month'): string
    {
        $id = (string) DB::scalar('select admin.create_plan(?, ?, null, ?, ?, ?, true)', [$code, 'Plano '.$code, $price, 'BRL', $interval]);
        DB::statement("select admin.set_plan_status(?, 'active')", [$id]);

        return $id;
    }

    /** Oferta local para testes do cadastro comercial; nenhum provedor externo. */
    protected function offerCommercialRegistration(): void
    {
        config(['n1rota.billing.gateway' => 'simulated', 'n1rota.sales.default_plan' => null]);
        $this->activeTestPlan('registration-test', '29.90');
    }

    /** Leitura de verificação, fora do escopo da aplicação (apenas em testes). */
    protected function profileOf(User $user, ProfileType $profileType = ProfileType::Owner): DriverProfile
    {
        return $this->asTenantOf($user, fn () => DriverProfile::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $this->tenantOf($user)->id)
            ->where('profile_type', $profileType)
            ->sole());
    }
}
