<?php

namespace App\Domain\Privacy\Notifications;

use App\Domain\Identity\Models\User;
use App\Notifications\Concerns\DeliveredByQueue;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class ConfirmAccountDeletionNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use DeliveredByQueue;

    public function __construct(private readonly string $token) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $minutes = config('n1rota.privacy.deletion_link_minutes');
        $url = config('n1rota.frontend_url').'/confirmar-exclusao?'.http_build_query(['token' => $this->token]);

        return (new MailMessage)
            ->subject('Confirme a exclusão da sua conta no N1Rota')
            ->greeting("Olá, {$notifiable->name}.")
            ->line('Recebemos um pedido para excluir a sua conta do N1Rota.')
            ->line('Ao confirmar, o acesso à conta é encerrado imediatamente. Recomendamos exportar seus dados antes.')
            ->action('Confirmar exclusão', $url)
            ->line("O link vale por {$minutes} minutos.")
            ->line('Se você não fez este pedido, ignore esta mensagem e troque sua senha.');
    }
}
