<?php

declare(strict_types=1);

namespace Async;

/**
 * Exceção lançada quando await() é cancelado pelo parâmetro $cancellation
 */
class AwaitCancelledException extends Exception
{
    public function __construct(
        string $message = "",
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }
}
