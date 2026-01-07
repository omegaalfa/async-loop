<?php

declare(strict_types=1);

namespace Async;

use Throwable;

/**
 * Cria e inicia uma nova corrotina
 */
function spawn(callable $callable, mixed ...$args): Coroutine
{
    $scheduler = Scheduler::getInstance();
    $coroutine = new Coroutine($callable, ...$args);
    $scheduler->enqueue($coroutine);
    return $coroutine;
}

/**
 * Aguarda uma Completable e retorna seu resultado
 * @throws Throwable
 */
function await(Completable $awaitable, ?Completable $cancellation = null): mixed
{
    $scheduler = Scheduler::getInstance();
    $currentCoroutine = $scheduler->getCurrentCoroutine();

    if ($currentCoroutine === null) {
        $mainCoroutine = new Coroutine(function () use ($awaitable, $cancellation) {
            return awaitInternal($awaitable, $cancellation);
        });
        $scheduler->enqueue($mainCoroutine);
        $scheduler->run();

        if ($mainCoroutine->getException()) {
            throw $mainCoroutine->getException();
        }
        return $mainCoroutine->getResult();
    }

    return awaitInternal($awaitable, $cancellation);
}

/**
 * Implementação interna de await
 * @throws Throwable
 */
function awaitInternal(Completable $awaitable, ?Completable $cancellation = null): mixed
{
    $scheduler = Scheduler::getInstance();
    $currentCoroutine = $scheduler->getCurrentCoroutine();

    $currentCoroutine?->setAwaitingInfo([
        'awaiting' => $awaitable instanceof Coroutine ? $awaitable->getId() : 'unknown',
        'hasTimeout' => $cancellation !== null,
    ]);

    if ($awaitable->isCompleted()) {
        if ($awaitable instanceof Coroutine) {
            if ($awaitable->getException()) {
                throw $awaitable->getException();
            }
            return $awaitable->getResult();
        }
        return null;
    }

    while (!$awaitable->isCompleted()) {
        if ($currentCoroutine !== null && $currentCoroutine->isCancellationRequested()) {
            throw $currentCoroutine->getException() ?? new Cancellation("Coroutine cancelled");
        }

        if ($cancellation !== null && $cancellation->isCompleted()) {
            throw new AwaitCancelledException("Await cancelled by timeout");
        }

        suspend();
    }

    if ($awaitable instanceof Coroutine) {
        if ($awaitable->getException()) {
            throw $awaitable->getException();
        }
        return $awaitable->getResult();
    }

    return null;
}

/**
 * Suspende a corrotina atual
 */
function suspend(): void
{
    $scheduler = Scheduler::getInstance();
    $currentCoroutine = $scheduler->getCurrentCoroutine();

    if ($currentCoroutine !== null) {
        $currentCoroutine->suspend();
    }
}

/**
 * Retorna a corrotina atualmente em execução
 */
function current_coroutine(): ?Coroutine
{
    return Scheduler::getInstance()->getCurrentCoroutine();
}

/**
 * Inicia shutdown gracioso
 * @throws Throwable
 */
function shutdown(?Cancellation $cancellation = null): void
{
    $scheduler = Scheduler::getInstance();
    $scheduler->gracefulShutdown();
}

/**
 * Retorna array de todas as corrotinas
 */
function get_coroutines(): array
{
    return Coroutine::getAllCoroutines();
}
