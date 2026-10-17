<?php

namespace App\Domain\Sales\Notifications;

use App\Domain\Identity\Models\User;
use App\Notifications\Concerns\DeliveredByQueue;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Pagamento confirmado: link para o motorista criar a própria senha.
 * Nenhuma senha é enviada por e-mail; o token só existe nesta mensagem
 * (no banco fica o hash SHA-256).
 */
final class ActivateAccountNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use DeliveredByQueue;

    public function __construct(
        private readonly string $token,
        private readonly string $intentPublicId,
        private readonly string $planName,
        private readonly bool $simulated,
    ) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $hours = config('n1rota.sales.activation_link_hours');
        $url = config('n1rota.frontend_url').'/ativar?'.http_build_query(['token' => $this->token, 'pedido' => $this->intentPublicId]);

        $message = (new MailMessage)
            ->subject('Ative sua conta do N1Rota')
            ->greeting("Olá, {$notifiable->name}!")
            ->line("O pagamento do plano {$this->planName} foi confirmado. Falta só criar sua senha para entrar.")
            ->action('Ativar minha conta', $url)
            ->line("O link vale por {$hours} horas e só pode ser usado uma vez.")
            ->line('Se você não fez esta contratação, ignore esta mensagem e fale com a Nissitech.');

        return $this->simulated
            ? $message->line('AMBIENTE DE TESTES: pagamento simulado, nenhuma cobrança real foi feita.')
            : $message;
    }
}
