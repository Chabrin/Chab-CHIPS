<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when a payment cannot be taken off an invoice, or put on one. The message is written for the person doing it,
 * so it is safe to show on screen.
 */
class PaymentReversalException extends RuntimeException
{
}
