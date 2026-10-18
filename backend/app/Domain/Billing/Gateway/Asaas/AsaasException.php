<?php

namespace App\Domain\Billing\Gateway\Asaas;

use RuntimeException;

/** Falha de comunicação ou erro de negócio devolvido pela API do Asaas (sem dados pessoais). */
final class AsaasException extends RuntimeException {}
