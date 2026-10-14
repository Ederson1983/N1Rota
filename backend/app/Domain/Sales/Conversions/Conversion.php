<?php

namespace App\Domain\Sales\Conversions;

use App\Domain\Sales\Enums\FunnelEvent;
use Carbon\CarbonImmutable;

/**
 * Dados mínimos de uma conversão. O e-mail só é enviado em hash SHA-256
 * normalizado (exigência das plataformas); identificadores de clique só
 * existem quando houve consentimento de publicidade.
 */
final readonly class Conversion
{
    public function __construct(
        public string $eventId,
        public FunnelEvent $event,
        public CarbonImmutable $occurredAt,
        public ?string $value,
        public ?string $currency,
        public ?string $email,
        public ?string $fbclid,
        public ?string $gclid,
        public ?string $gbraid,
        public ?string $wbraid,
        public ?string $sourceUrl,
    ) {}

    public function hashedEmail(): ?string
    {
        return $this->email === null ? null : hash('sha256', mb_strtolower(trim($this->email)));
    }

    /** Formato fbc da Meta a partir do fbclid capturado na chegada. */
    public function fbc(): ?string
    {
        return $this->fbclid === null ? null : 'fb.1.'.$this->occurredAt->getTimestampMs().'.'.$this->fbclid;
    }
}
