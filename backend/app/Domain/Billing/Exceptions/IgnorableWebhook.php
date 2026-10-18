<?php

namespace App\Domain\Billing\Exceptions;

use RuntimeException;

/**
 * Webhook autêntico, mas sem efeito para o N1Rota (evento que não usamos ou
 * cobrança sem assinatura). Responde 200 para o provedor não reenviar nem
 * pausar a fila, e não altera nada.
 */
final class IgnorableWebhook extends RuntimeException {}
