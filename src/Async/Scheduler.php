<?php

declare(strict_types=1);

namespace Async;

use Throwable;

/**
 * O Scheduler é responsável pela ordem de execução das corrotinas.
 */
final class Scheduler
{
    private static ?self $instance = null;
    private array $queue = [];
    private ?Coroutine $currentCoroutine = null;
    private bool $running = false;
    private bool $inShutdown = false;
    private Reactor $reactor;

    private function __construct()
    {
        $this->reactor = new Reactor();
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function enqueue(Coroutine $coroutine): void
    {
        if (!$coroutine->isCompleted()) {
            $this->queue[] = $coroutine;
            $coroutine->setQueued(true);
        }
    }

    public function setCurrentCoroutine(?Coroutine $coroutine): void
    {
        $this->currentCoroutine = $coroutine;
    }

    public function getCurrentCoroutine(): ?Coroutine
    {
        return $this->currentCoroutine;
    }

    public function run(): void
    {
        if ($this->running) {
            return;
        }

        $this->running = true;

        try {
            while ($this->hasWork()) {
                $this->tick();
            }
        } finally {
            $this->running = false;
        }

        if ($this->hasDeadlock()) {
            $this->handleDeadlock();
        }
    }

    public function tick(): void
    {
        $this->reactor->tick();

        if (!empty($this->queue)) {
            $coroutine = array_shift($this->queue);
            $coroutine->setQueued(false);

            $this->setCurrentCoroutine($coroutine);

            try {
                if ($coroutine->isCancellationRequested()) {
                    $cancellation = $coroutine->getException() ?? new Cancellation("Coroutine cancelled");
                    $coroutine->resume($cancellation);
                } else {
                    $coroutine->resume();
                }
            } catch (Throwable $e) {
                $this->gracefulShutdown($e);
            } finally {
                if (!$coroutine->isCompleted()) {
                    $this->enqueue($coroutine);
                } else {
                    Coroutine::removeCoroutine($coroutine->getId());
                }
                $this->setCurrentCoroutine(null);
            }
        }
    }

    private function hasWork(): bool
    {
        return !empty($this->queue) || $this->reactor->hasWork();
    }

    private function hasDeadlock(): bool
    {
        $allCoroutines = Coroutine::getAllCoroutines();
        $remaining = count($allCoroutines);

        if ($remaining === 0) {
            return false;
        }

        foreach ($allCoroutines as $coroutine) {
            if (!$coroutine->isCompleted() && !$coroutine->isSuspended()) {
                return false;
            }
        }

        if ($this->reactor->hasWork()) {
            return false;
        }

        return true;
    }

    private function handleDeadlock(): void
    {
        $allCoroutines = Coroutine::getAllCoroutines();
        $suspendedInfo = [];

        foreach ($allCoroutines as $coroutine) {
            if (!$coroutine->isCompleted() && $coroutine->isSuspended()) {
                $suspendedInfo[] = [
                    'id' => $coroutine->getId(),
                    'location' => $coroutine->getSuspendLocation(),
                ];
            }
        }

        $message = "Deadlock detectado: nenhuma corrotina ativa, " . count($suspendedInfo) . " corrotinas aguardando";
        
        throw new DeadlockCancellation($message);
    }

    public function gracefulShutdown(?Throwable $exception = null): void
    {
        if ($this->inShutdown) {
            return;
        }

        $this->inShutdown = true;

        $allCoroutines = Coroutine::getAllCoroutines();
        foreach ($allCoroutines as $coroutine) {
            if (!$coroutine->isCompleted()) {
                $coroutine->cancel(new Cancellation("Graceful shutdown"));
                $this->enqueue($coroutine);
            }
        }

        while (!empty($this->queue)) {
            $coroutine = array_shift($this->queue);
            try {
                if (!$coroutine->isCompleted()) {
                    $cancellation = $coroutine->getException() ?? new Cancellation("Graceful shutdown");
                    $coroutine->resume($cancellation);
                }
            } catch (Throwable) {
                // Ignora erros durante shutdown
            }
        }

        $this->reactor->close();

        if ($exception !== null) {
            throw $exception;
        }
    }

    public function getReactor(): Reactor
    {
        return $this->reactor;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }
}
