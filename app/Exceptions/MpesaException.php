<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class MpesaException extends RuntimeException
{
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
