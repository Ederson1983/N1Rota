<?php

namespace App\Console\Commands;

use App\Domain\Billing\Enums\BillingInterval;
use App\Domain\Billing\Enums\PlanStatus;
use App\Domain\Billing\Models\Plan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Cadastra ou atualiza um plano. Nome, preço e intervalo são sempre
 * informados por quem opera o sistema; o código não define valores.
 */
final class SavePlan extends Command
{
    protected $signature = 'n1rota:billing:plan
        {code : Código estável do plano}
        {name : Nome exibido}
        {price : Preço por intervalo, ex.: 19.90}
        {interval : month ou year}
        {--status=draft : draft, active ou retired}
        {--description= : Descrição exibida}
        {--test : Plano fictício de testes (só oferecido em local/testing)}';

    protected $description = 'Cadastra ou atualiza um plano comercial';

    public function handle(): int
    {
        $data = [
            'code' => $this->argument('code'),
            'name' => $this->argument('name'),
            'price_amount' => $this->argument('price'),
            'billing_interval' => $this->argument('interval'),
            'status' => $this->option('status'),
            'description' => $this->option('description'),
        ];

        $validator = Validator::make($data, [
            'code' => ['required', 'regex:/^[a-z0-9_-]{2,40}$/'],
            'name' => ['required', 'string', 'max:80'],
            'price_amount' => ['required', 'decimal:0,2', 'min:0', 'max:9999999.99'],
            'billing_interval' => ['required', 'in:'.implode(',', array_column(BillingInterval::cases(), 'value'))],
            'status' => ['required', 'in:'.implode(',', array_column(PlanStatus::cases(), 'value'))],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $plan = Plan::query()->where('code', $data['code'])->first() ?? new Plan;
        $plan->fill([...$data, 'is_test' => (bool) $this->option('test')])->save();

        $this->info("Plano {$plan->code} salvo ({$plan->status->value}).");

        return self::SUCCESS;
    }
}
