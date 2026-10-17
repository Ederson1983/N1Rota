<?php

namespace App\Domain\Identity\Notifications;

use App\Domain\Identity\EmailVerificationLink;
use App\Domain\Identity\Models\User;
use App\Notifications\Concerns\DeliveredByQueue;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class VerifyEmailNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use DeliveredByQueue;

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $minutes = config('n1rota.auth.verification_link_minutes');

        return (new MailMessage)
            ->subject('Confirme seu e-mail no N1Rota')
            ->greeting("Olá, {$notifiable->name}!")
            ->line('Confirme seu e-mail para começar a registrar seus ganhos e custos no N1Rota.')
            ->action('Confirmar e-mail', app(EmailVerificationLink::class)->for($notifiable))
            ->line("O link vale por {$minutes} minutos.")
            ->line('Se você não criou uma conta, ignore esta mensagem.');
    }
}
