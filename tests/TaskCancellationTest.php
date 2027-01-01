<?php

declare(strict_types=1);

use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\Task;
use Omegaalfa\Loop\TaskCancelled;
use PHPUnit\Framework\TestCase;

final class TaskCancellationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
    }

    public function testCancelBeforeStartDoesNotStartFiberAndIsAwaitable(): void
    {
        $started = false;
        $task = new Task(static function () use (&$started): void {
            $started = true;
        });

        self::assertTrue($task->cancel());
        self::assertFalse($task->cancel());
        Loop::get()->run();

        self::assertFalse($started);
        self::assertSame(Task::CANCELLED, $task->getState());
        try {
            $task->await();
            self::fail('Awaiting a cancelled task must throw TaskCancelled.');
        } catch (TaskCancelled) {
            self::assertTrue($task->isDone());
        }
    }

    public function testCancelDuringSleepRunsFinallyAndRemovesTimer(): void
    {
        $finallyRan = false;
        $task = new Task(static function () use (&$finallyRan): void {
            try {
                Loop::get()->sleep(60.0);
            } finally {
                $finallyRan = true;
            }
        });
        Loop::get()->defer(static fn () => $task->cancel());

        $started = hrtime(true);
        Loop::get()->run();

        self::assertLessThan(1_000_000_000, hrtime(true) - $started);
        self::assertTrue($finallyRan);
        self::assertSame(Task::CANCELLED, $task->getState());
        self::assertInstanceOf(TaskCancelled::class, $task->getError());
    }

    public function testCancelDuringReadRemovesRegistrationAndAllowsAnotherWaiter(): void
    {
        [$reader, $writer] = $this->socketPair();
        $task = new Task(static fn () => Loop::get()->waitReadable($reader));
        Loop::get()->defer(static fn () => $task->cancel());
        Loop::get()->run();

        self::assertSame(Task::CANCELLED, $task->getState());
        $next = new Task(static function () use ($reader): string {
            Loop::get()->waitReadable($reader);
            return (string) fread($reader, 1);
        });
        fwrite($writer, 'r');
        self::assertSame('r', $next->await());

        fclose($reader);
        fclose($writer);
    }

    public function testCancelDuringWriteRemovesRegistrationAndAllowsAnotherWaiter(): void
    {
        [$reader, $writer] = $this->socketPair();
        $task = new Task(static fn () => Loop::get()->waitWritable($writer));
        Loop::get()->defer(static fn () => $task->cancel());
        Loop::get()->run();

        self::assertSame(Task::CANCELLED, $task->getState());
        $next = new Task(static function () use ($writer): string {
            Loop::get()->waitWritable($writer);
            return 'writable';
        });
        self::assertSame('writable', $next->await());

        fclose($reader);
        fclose($writer);
    }

    public function testCancelDuringAwaitDetachesOnlyTheAwaitingTask(): void
    {
        $child = new Task(static function (): string {
            Loop::get()->pause();
            return 'child completed';
        });
        $parent = new Task(static function () use ($child): string {
            $result = $child->await();
            if (!is_string($result)) {
                throw new \LogicException('Expected a string child result.');
            }
            return $result;
        });
        Loop::get()->defer(static fn () => $parent->cancel());
        Loop::get()->run();

        self::assertSame(Task::CANCELLED, $parent->getState());
        self::assertSame(Task::COMPLETED, $child->getState());
        self::assertSame('child completed', $child->await());
    }

    public function testCancelCompletedTaskIsNoOp(): void
    {
        $task = new Task(static fn (): int => 42);
        self::assertSame(42, $task->await());
        self::assertFalse($task->cancel());
        self::assertSame(Task::COMPLETED, $task->getState());
    }

    public function testStartingOrResumingFromAnInvalidStateIsRejected(): void
    {
        $task = new Task(static fn (): int => 42);
        self::assertSame(42, $task->await());

        $this->expectException(\LogicException::class);
        $task->resume();
    }

    public function testThrowFromWaitRejectsACompletedTask(): void
    {
        $task = new Task(static fn (): int => 42);
        self::assertSame(42, $task->await());

        $this->expectException(\LogicException::class);
        $task->throwFromWait(new RuntimeException('stale wait'));
    }

    public function testThrowFromWaitResumesSuspendedTaskWithTheOriginalError(): void
    {
        $task = new Task(static function (): never {
            Loop::get()->pause();
            throw new LogicException('unreachable');
        });
        Loop::get()->defer(static fn () => Loop::get()->stop());
        Loop::get()->run();

        self::assertSame(Task::SUSPENDED, $task->getState());
        $task->throwFromWait(new RuntimeException('driver failure'));

        self::assertSame(Task::FAILED, $task->getState());
        self::assertInstanceOf(RuntimeException::class, $task->getError());
        self::assertSame('driver failure', $task->getError()->getMessage());
        try {
            $task->await();
            self::fail('Expected the original driver error.');
        } catch (RuntimeException $error) {
            self::assertSame('driver failure', $error->getMessage());
        }
    }

    /** @return array{0: resource, 1: resource} */
    private function socketPair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false || !isset($pair[0], $pair[1]) || !is_resource($pair[0]) || !is_resource($pair[1])) {
            self::fail('Unable to create a socket pair.');
        }
        stream_set_blocking($pair[0], false);
        stream_set_blocking($pair[1], false);
        return [$pair[0], $pair[1]];
    }

    public function testCancellingQueuedTaskWakesTasksAlreadyAwaitingIt(): void
    {
        /** @var array{task: Task|null} $victimHolder */
        $victimHolder = ['task' => null];
        $waiter = new Task(static function () use (&$victimHolder): string {
            try {
                if (!$victimHolder['task'] instanceof Task) {
                    throw new \LogicException('Victim task was not initialized.');
                }
                $victimHolder['task']->await();

                return 'completed';
            } catch (TaskCancelled) {
                return 'cancelled';
            }
        });
        new Task(static function () use (&$victimHolder): void {
            if (!$victimHolder['task'] instanceof Task) {
                throw new \LogicException('Victim task was not initialized.');
            }
            $victimHolder['task']->cancel();
        });
        $victim = new Task(static fn (): int => 42);
        $victimHolder['task'] = $victim;

        Loop::get()->run();

        self::assertSame(Task::CANCELLED, $victim->getState());
        self::assertSame('cancelled', $waiter->await());
    }
}
