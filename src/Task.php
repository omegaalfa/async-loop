<?php

declare(strict_types=1);

namespace Omegaalfa\Loop;

use Fiber;
use LogicException;
use Throwable;

final class Task
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const SUSPENDED = 'suspended';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';

    private static int $nextId = 1;
    private static bool $statsTrackingEnabled = false;
    private readonly int $id;
    private string $state = self::QUEUED;
    private mixed $result = null;
    private ?Throwable $error = null;
    private bool $cancellationRequested = false;
    private bool $cancellationDelivered = false;
    /** @var list<WaitHandle> */
    private array $waiters = [];
    /** @var Fiber<null, mixed, void, mixed> */
    private readonly Fiber $fiber;

    public function __construct(callable $fn)
    {
        $this->id = self::$nextId++;
        $taskReference = \WeakReference::create($this);
        $this->fiber = new Fiber(static function () use ($fn, $taskReference): void {
            $task = $taskReference->get();
            if (!$task instanceof self) {
                return;
            }

            try {
                $task->result = $fn();
                $task->setState(self::COMPLETED);
            } catch (TaskCancelled $e) {
                $task->error = $e;
                $task->setState(self::CANCELLED);
            } catch (Throwable $e) {
                $task->error = $e;
                $task->setState(self::FAILED);
            }

            Loop::get()->taskCompleted($task, $task->state === self::FAILED ? $task->error : null);
            Loop::get()->completeWaiters($task);
        });

        Loop::get()->registerTask($this, $this->fiber);
        Loop::get()->startTask($this);
    }

    private function setState(string $state): void
    {
        if (self::$statsTrackingEnabled
            || $state === self::COMPLETED
            || $state === self::CANCELLED
            || $state === self::FAILED
        ) {
            Loop::get()->taskStateChanged($this->state, $state);
        }
        $this->state = $state;
    }

    /** @internal Enable state counters after the first Loop stats snapshot. */
    public static function enableStatsTracking(): void
    {
        self::$statsTrackingEnabled = true;
    }

    /** @internal */
    public static function isStatsTrackingEnabled(): bool
    {
        return self::$statsTrackingEnabled;
    }

    public function start(): void
    {
        if ($this->state === self::CANCELLED) {
            return;
        }
        if ($this->state !== self::QUEUED || $this->fiber->isStarted()) {
            throw new LogicException("Task #{$this->id} cannot start from state {$this->state}.");
        }

        $this->setState(self::RUNNING);
        Loop::get()->recordContextSwitch();
        $this->fiber->start();
        $this->markSuspendedIfNeeded();
    }

    private function markSuspendedIfNeeded(): void
    {
        if ($this->state === self::RUNNING && $this->fiber->isSuspended()) {
            $this->setState(self::SUSPENDED);
        }
    }

    public function resume(): void
    {
        if ($this->state !== self::SUSPENDED || !$this->fiber->isSuspended()) {
            throw new LogicException("Task #{$this->id} cannot resume from state {$this->state}.");
        }

        $this->setState(self::RUNNING);
        Loop::get()->recordContextSwitch();
        $this->fiber->resume();
        $this->markSuspendedIfNeeded();
    }

    public function await(): mixed
    {
        Loop::get()->taskObserved($this);
        if (!$this->isDone()) {
            $current = Fiber::getCurrent();
            if ($current === null) {
                // Top-level code: drive the loop until this task completes.
                Loop::get()->run(function (): bool {
                    if (!$this->isDone()) {
                        return false;
                    }
                    Loop::get()->taskObserved($this);
                    return true;
                });
                if (!in_array($this->getState(), [self::COMPLETED, self::FAILED, self::CANCELLED], true)) {
                    throw new LogicException("Task #{$this->id} did not complete while the loop was running.");
                }
            } else {
                Loop::get()->suspendOnTask($this);
            }
        }

        Loop::get()->taskObserved($this);
        return $this->error === null ? $this->result : throw $this->error;
    }

    public function isDone(): bool
    {
        return $this->state === self::COMPLETED || $this->state === self::FAILED || $this->state === self::CANCELLED;
    }

    public function getState(): string
    {
        return $this->state;
    }

    /** Request cooperative cancellation. Returns false if already terminal/requested. */
    public function cancel(): bool
    {
        if ($this->isDone() || $this->cancellationRequested) {
            return false;
        }

        $this->cancellationRequested = true;
        if ($this->state === self::QUEUED) {
            $this->setState(self::CANCELLED);
            $this->error = new TaskCancelled("Task #{$this->id} was cancelled before it started.");
            Loop::get()->taskCompleted($this, null);
            // Tasks already awaiting this one must be resumed with cancellation.
            Loop::get()->completeWaiters($this);
            return true;
        }

        if ($this->state === self::SUSPENDED) {
            Loop::get()->cancelTask($this);
        }
        // A running Fiber observes this request at its next loop suspension point.
        return true;
    }

    /** @internal */
    public function deliverCancellation(): void
    {
        if (!$this->cancellationRequested || $this->cancellationDelivered || $this->state !== self::SUSPENDED) {
            return;
        }
        if (!$this->fiber->isSuspended()) {
            return;
        }

        $this->cancellationDelivered = true;
        $this->setState(self::RUNNING);
        $this->fiber->throw(new TaskCancelled("Task #{$this->id} was cancelled."));
        $this->markSuspendedIfNeeded();
    }

    /** @internal Deliver a driver error at the suspended I/O operation. */
    public function throwFromWait(Throwable $error): void
    {
        if ($this->state !== self::SUSPENDED || !$this->fiber->isSuspended()) {
            throw new LogicException("Task #{$this->id} cannot receive an I/O error from state {$this->state}.");
        }
        $this->setState(self::RUNNING);
        $this->fiber->throw($error);
        $this->markSuspendedIfNeeded();
    }

    /** @internal Throw at the next cooperative checkpoint in the running Fiber. */
    public function throwIfCancellationRequested(): void
    {
        if ($this->cancellationRequested && !$this->cancellationDelivered) {
            $this->cancellationDelivered = true;
            throw new TaskCancelled("Task #{$this->id} was cancelled.");
        }
    }

    /** @internal */
    public function addWaiter(WaitHandle $waiter): void
    {
        $this->waiters[] = $waiter;
    }

    /** @internal */
    public function removeWaiter(WaitHandle $waiter): void
    {
        $this->waiters = array_values(array_filter(
            $this->waiters,
            static fn (WaitHandle $candidate): bool => $candidate !== $waiter,
        ));
    }

    /**
     * @return list<WaitHandle>
     * @internal
     */
    public function takeWaiters(): array
    {
        $waiters = $this->waiters;
        $this->waiters = [];
        return $waiters;
    }

    /**
     * @return Fiber<null, mixed, void, mixed>
     * @internal
     */
    public function getFiber(): Fiber
    {
        return $this->fiber;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getError(): ?Throwable
    {
        return $this->error;
    }

    /** @internal Cleanup code may keep using cooperative waits during shutdown. */
    public function isCancellationCleanup(): bool
    {
        return $this->cancellationRequested && $this->cancellationDelivered && !$this->isDone();
    }
}
