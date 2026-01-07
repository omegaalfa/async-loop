<?php

declare(strict_types=1);

namespace Async;

use Fiber;
use Throwable;

/**
 * Representa uma corrotina - uma unidade executável que pode ser suspensa e resumida.
 */
final class Coroutine implements Completable
{
    private int $id;
    private Fiber $fiber;
    private mixed $result = null;
    private ?Throwable $exception = null;
    private bool $started = false;
    private bool $running = false;
    private bool $queued = false;
    private bool $suspended = false;
    private bool $completed = false;
    private bool $cancelled = false;
    private bool $cancellationRequested = false;
    private ?Throwable $cancellation = null;
    
    private ?array $spawnFileAndLine = null;
    private ?array $suspendFileAndLine = null;
    private array $awaitingInfo = [];
    private array $finallyCallbacks = [];

    private static int $nextId = 1;
    private static array $allCoroutines = [];

    public function __construct(callable $callable, mixed ...$args)
    {
        $this->id = self::$nextId++;
        self::$allCoroutines[$this->id] = $this;

        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $caller = $trace[1] ?? [];
        $this->spawnFileAndLine = [
            $caller['file'] ?? '',
            $caller['line'] ?? 0
        ];

        $this->fiber = new Fiber(function () use ($callable, $args) {
            try {
                $this->running = true;
                $this->started = true;
                
                $result = $callable(...$args);
                
                $this->result = $result;
                $this->running = false;
                $this->suspended = false;
            } catch (Throwable $e) {
                $this->exception = $e;
                $this->running = false;
                $this->suspended = false;
            } finally {
                $this->completed = true;
                $this->running = false;
                $this->cancelled = $this->cancellationRequested;
                $this->executeFinally();
            }
        });
    }

    public function getId(): int { return $this->id; }
    public function cancel(?\Cancellation $cancellation = null): void {
        if ($this->completed) return;
        $this->cancellationRequested = true;
        if ($cancellation !== null && $this->cancellation === null) {
            $this->cancellation = $cancellation;
        } else if ($cancellation === null && $this->cancellation === null) {
            $this->cancellation = new Cancellation("Coroutine cancelled");
        }
    }

    public function finally(callable $callback): void {
        $this->finallyCallbacks[] = $callback;
        if ($this->completed) {
            $this->executeCallback($callback);
        }
    }

    public function getResult(): mixed { return !$this->completed ? null : $this->result; }
    public function getException(): ?Throwable {
        if (!$this->completed) return null;
        if ($this->cancellationRequested && $this->cancellation !== null) {
            return $this->cancellation;
        }
        return $this->exception;
    }

    public function isStarted(): bool { return $this->started; }
    public function isRunning(): bool { return $this->running; }
    public function isQueued(): bool { return $this->queued; }
    public function isSuspended(): bool { return $this->suspended; }
    public function isCancelled(): bool { return $this->cancelled; }
    public function isCancellationRequested(): bool { return $this->cancellationRequested; }
    public function isCompleted(): bool { return $this->completed; }

    public function getTrace(int $options = DEBUG_BACKTRACE_PROVIDE_OBJECT, int $limit = 0): ?array {
        if (!$this->started) return null;
        try {
            if (method_exists($this->fiber, 'getTrace')) {
                return $this->fiber->getTrace($options, $limit);
            }
        } catch (Throwable) {}
        return null;
    }

    public function getSpawnFileAndLine(): array { return $this->spawnFileAndLine ?? ['', 0]; }
    public function getSpawnLocation(): string {
        [$file, $line] = $this->getSpawnFileAndLine();
        return $file . ':' . $line;
    }

    public function getSuspendFileAndLine(): array { return $this->suspendFileAndLine ?? ['', 0]; }
    public function getSuspendLocation(): string {
        [$file, $line] = $this->getSuspendFileAndLine();
        return $file . ':' . $line;
    }

    public function getAwaitingInfo(): array { return $this->awaitingInfo; }

    public function resume(?Throwable $exception = null): mixed {
        if ($this->completed) {
            if ($this->exception) throw $this->exception;
            return $this->result;
        }

        try {
            $this->running = true;
            $this->suspended = false;
            
            if (!$this->fiber->isStarted()) {
                return $this->fiber->start();
            }

            if ($exception !== null) {
                return $this->fiber->throw($exception);
            }

            return $this->fiber->resume();
        } catch (Throwable $e) {
            $this->exception = $e;
            $this->completed = true;
            $this->running = false;
            throw $e;
        }
    }

    public function suspend(): void {
        if (!$this->fiber->isStarted()) return;

        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1);
        $this->suspendFileAndLine = [
            $trace[0]['file'] ?? '',
            $trace[0]['line'] ?? 0
        ];

        $this->suspended = true;
        Fiber::suspend();
    }

    public function getFiber(): Fiber { return $this->fiber; }
    public function setQueued(bool $queued): void { $this->queued = $queued; }
    public function setAwaitingInfo(array $info): void { $this->awaitingInfo = $info; }

    public static function getAllCoroutines(): array { return self::$allCoroutines; }
    public static function removeCoroutine(int $id): void { unset(self::$allCoroutines[$id]); }

    private function executeFinally(): void {
        foreach ($this->finallyCallbacks as $callback) {
            $this->executeCallback($callback);
        }
    }

    private function executeCallback(callable $callback): void {
        try {
            $callback($this);
        } catch (Throwable $e) {
            error_log("Erro em finally callback: " . $e->getMessage());
        }
    }
}