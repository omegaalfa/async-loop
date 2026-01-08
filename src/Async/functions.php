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

/**
 * Aguarda múltiplas Completable em paralelo e retorna array com resultados
 * Mantém a ordem dos resultados conforme o array de entrada
 * 
 * @param array<Completable> $awaitables Array de Completable para aguardar
 * @param ?Completable $cancellation Cancelamento opcional para timeout
 * @return array Array com resultados na mesma ordem dos inputs
 * @throws Throwable Se alguma corrotina lançar exceção
 */
function awaitAll(array $awaitables, ?Completable $cancellation = null): array
{
    if (empty($awaitables)) {
        return [];
    }

    $scheduler = Scheduler::getInstance();
    $currentCoroutine = $scheduler->getCurrentCoroutine();

    // Se chamado fora de uma corrotina, criar uma corrotina wrapper
    if ($currentCoroutine === null) {
        $mainCoroutine = new Coroutine(function () use ($awaitables, $cancellation) {
            return awaitAllInternal($awaitables, $cancellation);
        });
        $scheduler->enqueue($mainCoroutine);
        $scheduler->run();

        if ($mainCoroutine->getException()) {
            throw $mainCoroutine->getException();
        }
        return $mainCoroutine->getResult();
    }

    return awaitAllInternal($awaitables, $cancellation);
}

/**
 * Implementação interna de awaitAll
 * 
 * @param array<Completable> $awaitables Array de Completable para aguardar
 * @param ?Completable $cancellation Cancelamento opcional
 * @return array Array com resultados na mesma ordem
 * @throws Throwable
 */
function awaitAllInternal(array $awaitables, ?Completable $cancellation = null): array
{
    $scheduler = Scheduler::getInstance();
    $currentCoroutine = $scheduler->getCurrentCoroutine();

    // Indexar para manter a ordem
    $results = [];
    $pending = [];

    foreach ($awaitables as $index => $awaitable) {
        if ($awaitable->isCompleted()) {
            // Se já completada, obter resultado imediatamente
            if ($awaitable instanceof Coroutine) {
                if ($awaitable->getException()) {
                    throw $awaitable->getException();
                }
                $results[$index] = $awaitable->getResult();
            } else {
                $results[$index] = null;
            }
        } else {
            // Marcar como pendente
            $pending[$index] = $awaitable;
        }
    }

    // Se todas já estão completadas, retornar
    if (empty($pending)) {
        // Reordenar para manter ordem numérica
        ksort($results);
        return array_values($results);
    }

    // Aguardar todas as pendentes
    while (!empty($pending)) {
        // Verificar cancelamento
        if ($currentCoroutine !== null && $currentCoroutine->isCancellationRequested()) {
            throw $currentCoroutine->getException() ?? new Cancellation("Coroutine cancelled");
        }

        // Verificar timeout
        if ($cancellation !== null && $cancellation->isCompleted()) {
            throw new AwaitCancelledException("AwaitAll cancelled by timeout");
        }

        // Verificar completadas
        $stillPending = [];
        foreach ($pending as $index => $awaitable) {
            if ($awaitable->isCompleted()) {
                if ($awaitable instanceof Coroutine) {
                    if ($awaitable->getException()) {
                        throw $awaitable->getException();
                    }
                    $results[$index] = $awaitable->getResult();
                } else {
                    $results[$index] = null;
                }
            } else {
                $stillPending[$index] = $awaitable;
            }
        }

        $pending = $stillPending;

        // Se ainda há pendentes, suspender e deixar outras corrotinas rodarem
        if (!empty($pending)) {
            suspend();
        }
    }

    // Reordenar e retornar resultados na ordem original
    ksort($results);
    return array_values($results);
}
