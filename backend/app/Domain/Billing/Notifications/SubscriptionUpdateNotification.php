<?php

namespace App\Domain\Billing\Notifications;

use App\Domain\Identity\Models\User;
use App\Notifications\Concerns\DeliveredByQueue;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Avisos comerciais da assinatura ao titular da conta. Nunca contém dados
 * financeiros do motorista; só a situação da assinatura e datas.
 * Cobranças do provedor simulado são identificadas como simulação.
 */
final class SubscriptionUpdateNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use DeliveredByQueue;

    public const CANCELLATION_SCHEDULED = 'cancellation_scheduled';

    public const CANCELLATION_REVOKED = 'cancellation_revoked';

    public const ENDED = 'ended';

    public const RENEWED = 'renewed';

    public const PAYMENT_FAILED = 'payment_failed';

    public const REFUNDED = 'refunded';

    public const PIX_CHARGE = 'pix_charge';

    public const PAYMENT_METHOD_CHANGED = 'payment_method_changed';

    public function __construct(
        public readonly string $kind,
        private readonly string $planName,
        private readonly ?CarbonImmutable $date,
        private readonly bool $simulated,
        private readonly string $timezone = 'America/Sao_Paulo',
    ) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $date = $this->date?->setTimezone($this->timezone)->format('d/m/Y');
        $url = config('n1rota.frontend_url').'/assinatura';

        [$subject, $lines] = match ($this->kind) {
            self::CANCELLATION_SCHEDULED => ['Cancelamento da assinatura registrado', [
                "Recebemos o pedido de cancelamento do plano {$this->planName}. Não haverá nova cobrança.",
                "Você mantém o acesso completo até {$date}. Até lá, é possível desfazer o pedido na tela Assinatura.",
            ]],
            self::CANCELLATION_REVOKED => ['Cancelamento desfeito', [
                "O pedido de cancelamento do plano {$this->planName} foi desfeito. A assinatura segue ativa, com renovação em {$date}.",
            ]],
            self::ENDED => ['Assinatura encerrada', [
                "A assinatura do plano {$this->planName} foi encerrada em {$date}.",
                'Seus dados continuam disponíveis para consulta, exportação e exclusão. Para voltar a usar todos os módulos, assine novamente.',
            ]],
            self::RENEWED => ['Assinatura renovada', [
                "O pagamento da renovação do plano {$this->planName} foi confirmado. Próximo vencimento: {$date}.",
            ]],
            self::PAYMENT_FAILED => ['Pagamento não aprovado', [
                "O pagamento do plano {$this->planName} não foi aprovado pelo provedor.",
                'Confira a forma de pagamento na tela Assinatura. O acesso continua completo por 7 dias após o vencimento; depois, fica só para consulta e exportação até o pagamento ser confirmado (a reativação é automática).',
            ]],
            self::REFUNDED => ['Estorno registrado', [
                "O provedor informou o estorno de um pagamento do plano {$this->planName}.",
            ]],
            self::PIX_CHARGE => ['Cobrança Pix do mês disponível', [
                "A cobrança mensal do plano {$this->planName} está disponível".($date ? ", com vencimento em {$date}." : '.'),
                'O código Pix (QR Code e copia e cola) está na tela Assinatura. O acesso continua completo até 7 dias após o vencimento.',
            ]],
            self::PAYMENT_METHOD_CHANGED => ['Forma de pagamento alterada', [
                "A forma de pagamento do plano {$this->planName} foi alterada e vale a partir da próxima cobrança".($date ? " ({$date})." : '.'),
                'O período já pago não muda e nenhuma cobrança extra é gerada.',
            ]],
        };

        $message = (new MailMessage)->subject($subject)->greeting("Olá, {$notifiable->name}!");
        if ($this->simulated) {
            $message->line('[SIMULAÇÃO] Ambiente de testes: nenhum valor foi cobrado ou devolvido de verdade.');
        }
        foreach ($lines as $line) {
            $message->line($line);
        }

        return $message->action('Ver minha assinatura', $url)
            ->line('Dúvidas: '.config('n1rota.support_email').'.');
    }
}
