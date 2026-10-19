<?php

namespace App\Domain\Sales\Notifications;

use App\Domain\Identity\Models\User;
use App\Notifications\Concerns\DeliveredByQueue;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class ResumeCheckoutNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use DeliveredByQueue;

    public function __construct(private readonly string $publicId) {}

    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Continue sua contratação do N1Rota')
            ->line('Acompanhe ou retome sua contratação pelo link abaixo. Não é necessário entrar no N1Rota.')
            ->line('O acesso ao sistema só será liberado após o primeiro pagamento confirmado e a validação do e-mail. Se o endereço foi informado por outra pessoa, ignore esta mensagem.')
            ->action('Acompanhar contratação', config('n1rota.frontend_url').'/contratar/'.$this->publicId)
            ->line('Para cancelamento ou arrependimento, inclusive antes da ativação, fale com a Nissitech: nissilab.tech@gmail.com.');
    }
}
