<?php

namespace App\Domain\Evaluation\Notifications;

use App\Domain\Identity\Models\User;
use App\Notifications\Concerns\DeliveredByQueue;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Aviso de liberação do acesso de avaliação (sem cobrança, sem renovação). */
final class EvaluationGrantedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use DeliveredByQueue;

    public function __construct(
        private readonly int $days,
        private readonly CarbonImmutable $endsAt,
        private readonly string $timezone = 'America/Sao_Paulo',
    ) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $until = $this->endsAt->setTimezone($this->timezone)->format('d/m/Y \à\s H:i');
        $url = rtrim((string) config('n1rota.frontend_url'), '/').'/avaliar';

        return (new MailMessage)
            ->subject('Você faz parte do Programa de Avaliação do N1Rota')
            ->greeting("Olá, {$notifiable->name}!")
            ->line("Você faz parte do Programa de Avaliação do N1Rota por {$this->days} dias, até {$until}.")
            ->line('Não há cobrança neste período e ele não se renova nem vira assinatura automaticamente.')
            ->action('Avaliar o N1Rota', $url)
            ->line('Sua opinião sobre o que funcionou e o que pode melhorar pode ser registrada a qualquer momento em "Avaliar o N1Rota".');
    }
}
