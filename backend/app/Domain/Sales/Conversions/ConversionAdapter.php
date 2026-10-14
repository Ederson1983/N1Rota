<?php

namespace App\Domain\Sales\Conversions;

/** Envio de uma conversão confirmada pelo servidor para uma plataforma de anúncios. */
interface ConversionAdapter
{
    /** Credenciais completas e envio habilitado neste ambiente. */
    public function isEnabled(): bool;

    /** @throws ConversionRejected resposta de erro da plataforma */
    public function send(Conversion $conversion): void;
}
