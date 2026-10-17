<?php

namespace App\Domain\Sales\Notifications;

use App\Domain\Identity\Models\User;
use App\Notifications\Concerns\DeliveredByQueue;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Pagamento confirmado para uma conta que já existia: basta entrar. */
final class SubscriptionConfirmedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use DeliveredByQueue;

    public function __construct(private readonly string $planName) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Assinatura do N1Rota confirmada')
            ->greeting("Olá, {$notifiable->name}!")
            ->line("O pagamento do plano {$this->planName} foi confirmado e a assinatura já está ativa na sua conta.")
            ->action('Entrar no N1Rota', config('n1rota.frontend_url').'/entrar')
            ->line('Se você não reconhece esta contratação, fale com a Nissitech.');
    }
}
