<?php

declare(strict_types=1);

namespace Async;

/**
 * Fatal error lançado quando um deadlock é detectado
 */
class DeadlockCancellation extends Cancellation
{
    public function __construct(
        string $message = "",
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }
}
