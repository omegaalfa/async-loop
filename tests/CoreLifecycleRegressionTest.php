<?php

declare(strict_types=1);

use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\StreamSelectDriver;
use Omegaalfa\Loop\Task;
use PHPUnit\Framework\TestCase;

final class CoreLifecycleRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
    }

    public function testFirstTopLevelAwaitThrowsTheOriginalErrorAndObservesIt(): void
    {
        $error = new DomainException('original failure');
        $task = new Task(static fn () => throw $error);
        try {
            $task->await();
            self::fail('Expected task failure.');
        } catch (Throwable $caught) {
            self::assertSame($error, $caught);
        }
        Loop::get()->run();
        self::assertSame(Task::FAILED, $task->getState());
    }

    public function testAwaitStillReportsAnUnrelatedUnobservedError(): void
    {
        $error = new RuntimeException('detached failure');
        $other = new Task(static fn () => throw $error);
        $target = new Task(static fn (): int => 42);
        try {
            $target->await();
            self::fail('Unrelated failure must remain visible.');
        } catch (LogicException $caught) {
            self::assertSame($error, $caught->getPrevious());
        }
        try {
            $other->await();
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertSame(42, $target->await());
    }

    public function testInterruptedTopLevelAwaitDoesNotClaimAFutureFailure(): void
    {
        $error = new RuntimeException('later failure');
        $task = new Task(static function () use ($error): never {
            Loop::get()->pause();
            throw $error;
        });
        Loop::get()->defer(static fn () => Loop::get()->stop());
        try {
            $task->await();
            self::fail('Stopped await must report incomplete task.');
        } catch (LogicException $caught) {
            self::assertStringContainsString('did not complete', $caught->getMessage());
        }
        try {
            Loop::get()->run();
            self::fail('Future detached failure must be reported.');
        } catch (LogicException $caught) {
            self::assertSame($error, $caught->getPrevious());
        }
        try {
            $task->await();
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
    }

    public function testCallbackFailureDoesNotConsumeTheAwaitedTaskFailure(): void
    {
        $taskError = new RuntimeException('task failed before callback');
        $callbackError = new DomainException('callback failure');
        $task = new Task(static fn () => throw $taskError);
        Loop::get()->defer(static fn () => throw $callbackError);
        try {
            $task->await();
            self::fail('Expected callback exception.');
        } catch (Throwable $caught) {
            self::assertSame($callbackError, $caught);
        }
        try {
            Loop::get()->run();
            self::fail('The undelivered task failure must still be reported.');
        } catch (LogicException $caught) {
            self::assertSame($taskError, $caught->getPrevious());
        }
        try {
            $task->await();
        } catch (RuntimeException $caught) {
            self::assertSame($taskError, $caught);
        }
    }

    public function testStopPredicatePropagatesItsOriginalException(): void
    {
        $error = new DomainException('stop predicate failed');

        try {
            Loop::get()->run(static function () use ($error): bool {
                throw $error;
            });
            self::fail('Expected the stop predicate exception to propagate.');
        } catch (Throwable $caught) {
            self::assertSame($error, $caught);
        }
    }

    public function testConfiguredDriverCannotBeReplacedWhileTheLoopExists(): void
    {
        $loop = Loop::get();

        $this->expectException(LogicException::class);
        Loop::get(new StreamSelectDriver());
    }

    public function testRejectedReentrantAwaitDoesNotAffectTheOuterAwait(): void
    {
        $error = new RuntimeException('outer await failure');
        $task = new Task(static function () use ($error): never {
            Loop::get()->pause();
            throw $error;
        });
        Loop::get()->defer(static function () use ($task): void {
            try {
                $task->await();
                self::fail('A callback cannot drive a nested run.');
            } catch (LogicException $caught) {
                self::assertStringContainsString('already running', $caught->getMessage());
            }
        });
        try {
            $task->await();
            self::fail('Expected the original exception.');
        } catch (Throwable $caught) {
            self::assertSame($error, $caught);
        }
        Loop::get()->run();
    }

    public function testAwaitPreservesTheOriginalCleanupErrorAtTerminalShutdown(): void
    {
        $error = new RuntimeException('cleanup failed');
        $task = new Task(static function () use ($error): void {
            try {
                Loop::get()->sleep(60);
            } finally {
                throw $error;
            }
        });
        Loop::get()->defer(static fn () => Loop::get()->shutdown());
        try {
            $task->await();
            self::fail('Expected cleanup failure.');
        } catch (Throwable $caught) {
            self::assertSame($error, $caught);
        }
        self::assertSame(Loop::SHUT_DOWN, Loop::get()->getState());
    }

    public function testShutdownPreservesAnAlreadyQueuedCancellation(): void
    {
        $finished = false;
        $task = new Task(static function () use (&$finished): void {
            try {
                Loop::get()->sleep(60);
            } finally {
                $finished = true;
            }
        });
        Loop::get()->defer(static fn () => Loop::get()->stop());
        Loop::get()->run();
        $task->cancel();
        Loop::get()->shutdown();
        self::assertTrue($finished);
        self::assertSame(Task::CANCELLED, $task->getState());
        self::assertSame(Loop::SHUT_DOWN, Loop::get()->getState());
    }

    public function testShutdownPreservesATimerInAlreadyRunningCleanup(): void
    {
        $this->assertCleanupSurvivesShutdown('timer');
    }

    public function testShutdownPreservesAQueuedPauseInAlreadyRunningCleanup(): void
    {
        $this->assertCleanupSurvivesShutdown('pause');
    }

    public function testShutdownPreservesIoInAlreadyRunningCleanup(): void
    {
        $this->assertCleanupSurvivesShutdown('io');
    }

    private function assertCleanupSurvivesShutdown(string $kind): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        foreach ($pair as $stream) {
            stream_set_blocking($stream, false);
        }
        $entered = false;
        $finished = false;
        $userRan = false;
        $task = new Task(static function () use ($kind, $pair, &$entered, &$finished): void {
            try {
                Loop::get()->sleep(60);
            } finally {
                $entered = true;
                if ($kind === 'timer') {
                    Loop::get()->sleep(0.001);
                } elseif ($kind === 'pause') {
                    Loop::get()->pause();
                } else {
                    Loop::get()->waitReadable($pair[0], 1);
                    self::assertSame('x', fread($pair[0], 1));
                }
                $finished = true;
            }
        });
        Loop::get()->defer(static fn () => $task->cancel());
        Loop::get()->defer(static function (): void {
            Loop::get()->defer(static fn () => Loop::get()->stop());
        });
        Loop::get()->run();
        self::assertSame([true, false], [$entered, $finished]);
        Loop::get()->defer(static function () use (&$userRan): void {
            $userRan = true;
        });
        Loop::get()->after(0, static function () use (&$userRan): void {
            $userRan = true;
        });
        fwrite($pair[1], 'x');
        try {
            Loop::get()->shutdown();
            self::assertTrue($finished);
            self::assertFalse($userRan);
            self::assertSame(Task::CANCELLED, $task->getState());
            self::assertSame(Loop::SHUT_DOWN, Loop::get()->getState());
        } finally {
            foreach ($pair as $stream) {
                fclose($stream);
            }
        }
    }
}
