<?php

declare(strict_types=1);

namespace Async;

/**
 * Interface para single-assignment awaitables com leituras idempotentes.
 * 
 * Estende Awaitable com semântica de conclusão.
 * Um Completable completa uma única vez e preserva seu resultado final (valor ou exceção).
 */
interface Completable extends Awaitable
{
    /**
     * Solicita o cancelamento
     */
    public function cancel(?\Cancellation $cancellation = null): void;

    /**
     * Verifica se foi concluído (com sucesso, com exceção ou cancelado)
     */
    public function isCompleted(): bool;

    /**
     * Verifica se foi cancelado
     */
    public function isCancelled(): bool;
}
