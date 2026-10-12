<?php

namespace App\Domain\Billing\Exceptions;

use RuntimeException;

/** Webhook sem assinatura válida do provedor: descartado sem ser registrado. */
final class InvalidWebhookSignature extends RuntimeException {}
