<?php

namespace App\Console\Commands;

use App\Domain\Sales\Models\CheckoutSession;
use App\Domain\Sales\SimulatedCheckoutProvider;
use Illuminate\Console\Command;

/**
 * SOMENTE desenvolvimento/testes: entrega um resultado do provedor SIMULADO
 * para uma sessão de checkout — útil para pagamento confirmado com atraso
 * (depois de "pendente") e para reenviar o mesmo evento (--event-id).
 */
final class SimulateCheckoutWebhook extends Command
{
    protected $signature = 'n1rota:sales:simulate
        {reference : Referência do checkout (sim_chk_...)}
        {outcome : approve, pending, decline, cancel ou expire}
        {--event-id= : Reenvia um evento com este id (teste de webhook repetido)}';

    protected $description = 'Entrega um resultado do checkout SIMULADO (sem pagamento real)';

    public function handle(SimulatedCheckoutProvider $provider): int
    {
        if ($provider->gateway() === null) {
            $this->error('Provedor simulado indisponível (local/testing com N1ROTA_BILLING_GATEWAY=simulated).');

            return self::FAILURE;
        }

        $session = CheckoutSession::query()->where('provider', 'simulated')->where('provider_reference', (string) $this->argument('reference'))->first();

        if ($session === null || ! array_key_exists((string) $this->argument('outcome'), SimulatedCheckoutProvider::OUTCOMES)) {
            $this->error('Sessão de checkout ou resultado inválido.');

            return self::FAILURE;
        }

        $eventId = $this->option('event-id');
        $status = $provider->deliver($session, (string) $this->argument('outcome'), is_string($eventId) ? $eventId : null);
        $this->line("[SIMULAÇÃO] {$this->argument('outcome')}: webhook {$status}");

        return self::SUCCESS;
    }
}
