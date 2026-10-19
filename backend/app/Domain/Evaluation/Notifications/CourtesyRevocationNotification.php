<?php

namespace App\Domain\Evaluation\Notifications;

use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A fila pertence ao job: ele precisa confirmar o resultado do transporte antes de agendar. */
final class CourtesyRevocationNotification extends Notification
{
    public function __construct(private readonly bool $immediate, private readonly CarbonImmutable $earliestEnd) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject($this->immediate ? 'Encerramento da cortesia N1Rota' : 'Aviso prévio de encerramento da cortesia N1Rota')
            ->greeting("Olá, {$notifiable->name}!");

        if ($this->immediate) {
            $message->line('Sua licença de cortesia foi encerrada imediatamente por uma medida de prevenção a fraude, abuso ou segurança. Entre em contato com o atendimento para esclarecimentos.');
        } else {
            $date = $this->earliestEnd->setTimezone('America/Sao_Paulo')->format('d/m/Y \à\s H:i');
            $message->line('Sua licença de cortesia será encerrada. Você mantém o acesso completo por no mínimo 7 dias após o envio deste aviso.')
                ->line("O encerramento está previsto a partir de {$date}, horário de Brasília, respeitado esse prazo mínimo. A data efetiva, registrada após a confirmação do envio, pode ser consultada na tela Assinatura.")
                ->line('Se a licença tiver uma data de expiração natural anterior, essa data continua valendo: o aviso não prorroga a licença.');
        }

        return $message->line('A cortesia não se transforma em assinatura paga e não gera cobrança. Seus dados seguem preservados conforme as regras de retenção e exclusão aplicáveis.')
            ->action('Consultar minha cortesia', rtrim((string) config('n1rota.frontend_url'), '/').'/assinatura')
            ->line('Atendimento: nissilab.tech@gmail.com.');
    }
}
