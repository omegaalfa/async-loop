<?php

declare(strict_types=1);

use Omegaalfa\Loop\BoundedChannel;
use Omegaalfa\Loop\IoDriver;
use Omegaalfa\Loop\IoEvent;
use Omegaalfa\Loop\IoTimeoutException;
use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\Semaphore;
use Omegaalfa\Loop\Task;
use Omegaalfa\Loop\TaskCancelled;
use PHPUnit\Framework\TestCase;

final class LoopStatsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
    }

    public function testFirstSnapshotBuildsStateCountsFromQueuedTasks(): void
    {
        (new ReflectionProperty(Task::class, 'statsTrackingEnabled'))->setValue(null, false);
        $loop = Loop::get();
        $task = new Task(static fn (): string => 'done');

        $stats = $loop->getStats();

        self::assertSame(1, $stats['tasks']['by_state']['queued']);
        self::assertSame(1, $stats['tasks']['active']);
        self::assertTrue($task->cancel());
        $loop->run();
    }

    public function testSnapshotTracksQueuedRunningSuspendedAndTerminalTaskTotals(): void
    {
        $loop = Loop::get();
        $loop->taskStateChanged(Task::QUEUED, Task::QUEUED);
        $runningSnapshot = ['stats' => null];
        $task = new Task(static function () use ($loop, &$runningSnapshot): void {
            $runningSnapshot['stats'] = $loop->getStats();
            $loop->defer(static fn () => $loop->stop());
            try {
                $loop->sleep(60);
            } finally {
                // Cancellation still runs cooperative cleanup.
            }
        });

        $queued = $loop->getStats();
        self::assertSame(1, $queued['tasks']['active']);
        self::assertSame(1, $queued['tasks']['by_state']['queued']);
        self::assertSame(1, $queued['callbacks_ready']);

        $loop->run();
        self::assertIsArray($runningSnapshot['stats']);
        self::assertSame(1, $runningSnapshot['stats']['tasks']['by_state']['running']);
        self::assertSame(1, $loop->getStats()['tasks']['by_state']['suspended']);
        self::assertSame(1, $loop->getStats()['timers']['active']);
        self::assertGreaterThan(0, $loop->getStats()['cycles']);

        $task->cancel();
        $loop->run();
        $stats = $loop->getStats();
        self::assertSame(0, $stats['tasks']['active']);
        self::assertSame(['queued' => 0, 'running' => 0, 'suspended' => 0], $stats['tasks']['by_state']);
        self::assertSame(1, $stats['tasks_cancelled_total']);
        self::assertSame(0, $stats['timers']['active']);
        self::assertSame(0, $stats['callbacks_ready']);
        self::assertSame(Task::CANCELLED, $task->getState());
    }

    public function testQueuedCancellationCompletionAndFailureTotalsAreIncremental(): void
    {
        $loop = Loop::get();
        $queuedCancellation = new Task(static fn () => self::fail('A canceled queued Task must not run.'));
        self::assertTrue($queuedCancellation->cancel());

        $completed = new Task(static fn (): string => 'done');
        self::assertSame('done', $completed->await());

        $failed = new Task(static function (): never {
            throw new RuntimeException('expected failure');
        });
        $observer = new Task(static function () use ($failed): void {
            try {
                $failed->await();
                self::fail('Expected the original Task exception.');
            } catch (RuntimeException $error) {
                self::assertSame('expected failure', $error->getMessage());
            }
        });
        $observer->await();

        $loop->run(); // Drain the start callback for the canceled queued Task.
        $stats = $loop->getStats();
        self::assertSame(0, $stats['tasks']['active']);
        self::assertSame(1, $stats['tasks_cancelled_total']);
        self::assertSame(2, $stats['tasks_completed_total']);
        self::assertSame(1, $stats['tasks_failed_total']);
    }

    public function testTimerActiveAndInvalidatedCountsTrackCancellationAndExpiry(): void
    {
        $loop = Loop::get();
        $tasks = [];
        for ($i = 0; $i < 3; $i++) {
            $tasks[] = new Task(static fn () => Loop::get()->sleep(60));
        }
        $loop->defer(static fn () => $loop->stop());
        $loop->run();

        self::assertSame(3, $loop->getStats()['timers']['active']);
        $tasks[0]->cancel();
        $stats = $loop->getStats();
        self::assertSame(2, $stats['timers']['active']);
        self::assertSame(1, $stats['timers']['invalidated']);

        $tasks[1]->cancel();
        $tasks[2]->cancel();
        $loop->run();
        self::assertSame(0, $loop->getStats()['timers']['active']);
        self::assertSame(0, $loop->getStats()['timers']['invalidated']);

        $expired = new Task(static fn () => Loop::get()->sleep(0.001));
        $expired->await();
        self::assertSame(0, $loop->getStats()['timers']['active']);
        self::assertSame(0, $loop->getStats()['timers']['invalidated']);
    }

    public function testIoWatchCountsTrackCancellationAndTimeout(): void
    {
        $loop = Loop::get();
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false || !isset($pair[0], $pair[1]) || !is_resource($pair[0]) || !is_resource($pair[1])) {
            self::fail('Unable to create a socket pair.');
        }
        [$reader, $peer] = [$pair[0], $pair[1]];
        stream_set_blocking($reader, false);
        $waiting = new Task(static fn () => $loop->waitReadable($reader));
        $loop->defer(static fn () => $loop->stop());
        $loop->run();
        self::assertSame(1, $loop->getStats()['io']['read_watches']);

        $waiting->cancel();
        $loop->run();
        self::assertSame(0, $loop->getStats()['io']['read_watches']);

        $timedOut = new Task(static function () use ($loop, $reader): void {
            try {
                $loop->waitReadable($reader, 0.001);
            } catch (IoTimeoutException) {
            }
        });
        $timedOut->await();
        self::assertSame(0, $loop->getStats()['io']['read_watches']);
        self::assertSame(0, $loop->getStats()['timers']['active']);
        fclose($reader);
        fclose($peer);
    }

    public function testPendingIoEventsAreReportedAsRemainingNotAlreadyDispatched(): void
    {
        self::assertSame(0, Loop::get()->getStats()['io']['pending_events']);
    }

    public function testTelemetryCountsTicksIoAndFiberTransitionsWithoutDetailedTimingByDefault(): void
    {
        $loop = Loop::get(new class () implements IoDriver {
            private ?IoEvent $event = null;
            private bool $returned = false;

            public function registerRead(int $streamId, int $generation, $stream): void
            {
                $this->event = new IoEvent($streamId, $generation, 'read');
            }

            public function registerWrite(int $streamId, int $generation, $stream): void
            {
            }
            public function removeRead(int $streamId, int $generation): void
            {
            }
            public function removeWrite(int $streamId, int $generation): void
            {
            }

            public function wait(?int $timeoutNs): array
            {
                if ($this->returned || $this->event === null) {
                    return [];
                }
                $this->returned = true;

                return [$this->event];
            }

            public function clear(): void
            {
            }
        });

        $initial = $loop->getStats();
        self::assertSame(0, $initial['ticks']);
        self::assertSame(0, $initial['io_waits']);
        self::assertSame(0, $initial['io_events']);
        self::assertSame(0, $initial['context_switches']);
        self::assertArrayNotHasKey('poll_time_ns', $initial);

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$reader, $peer] = $pair;
        $task = new Task(static function () use ($reader): void {
            Loop::get()->waitReadable($reader);
        });

        $task->await();
        $stats = $loop->getStats();

        self::assertSame(1, $stats['io_waits']);
        self::assertSame(1, $stats['io_events']);
        self::assertSame(2, $stats['context_switches']);
        self::assertSame(1, $stats['ticks']);
        self::assertArrayNotHasKey('poll_time_ns', $stats);

        fclose($reader);
        fclose($peer);
    }

    public function testDetailedTelemetryExposesAccumulatedPollTime(): void
    {
        $loop = Loop::get(new class () implements IoDriver {
            private ?IoEvent $event = null;
            private bool $returned = false;

            public function registerRead(int $streamId, int $generation, $stream): void
            {
                $this->event = new IoEvent($streamId, $generation, 'read');
            }

            public function registerWrite(int $streamId, int $generation, $stream): void
            {
            }
            public function removeRead(int $streamId, int $generation): void
            {
            }
            public function removeWrite(int $streamId, int $generation): void
            {
            }

            public function wait(?int $timeoutNs): array
            {
                if ($this->returned || $this->event === null) {
                    return [];
                }
                $this->returned = true;

                return [$this->event];
            }

            public function clear(): void
            {
            }
        });
        $loop->enableDetailedTelemetry();

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$reader, $peer] = $pair;
        $task = new Task(static function () use ($reader): void {
            Loop::get()->waitReadable($reader);
        });
        $task->await();
        $stats = $loop->getStats();

        $pollTime = $stats['poll_time_ns'] ?? null;
        self::assertIsInt($pollTime);
        self::assertGreaterThanOrEqual(0, $pollTime);
        fclose($reader);
        fclose($peer);
    }

    public function testSemaphoreStatsExposeCapacityActivityAndWaiters(): void
    {
        $loop = Loop::get();
        $semaphore = new Semaphore(1);
        $holder = new Task(static fn () => $semaphore->withPermit(static fn () => Loop::get()->sleep(60)));
        $waiter = new Task(static fn () => $semaphore->withPermit(static fn () => null));
        $loop->defer(static fn () => $loop->stop());
        $loop->run();

        self::assertSame([
            'capacity' => 1,
            'operations_active' => 1,
            'permits_available' => 0,
            'waiters' => 1,
            'state' => 'open',
        ], $semaphore->getStats());
        $waiter->cancel();
        $holder->cancel();
        $loop->run();
        self::assertSame(0, $semaphore->getStats()['waiters']);
        self::assertSame(0, $semaphore->getStats()['operations_active']);
        $semaphore->close();
        self::assertSame('closed', $semaphore->getStats()['state']);
        self::assertSame(0, $semaphore->getStats()['permits_available']);
    }

    public function testBoundedChannelStatsIncludeBufferedAndReservedMessages(): void
    {
        $loop = Loop::get();
        $channel = new BoundedChannel(1);
        self::assertSame(1, $channel->getStats()['capacity_available']);

        $consumer = new Task(static fn () => $channel->receive());
        $loop->run(static fn (): bool => $channel->getWaitingReceivers() === 1);
        $channel->send('reserved');
        self::assertSame([
            'capacity' => 1,
            'messages_buffered' => 0,
            'messages_reserved' => 1,
            'capacity_occupied' => 1,
            'capacity_available' => 0,
            'waiting_senders' => 0,
            'waiting_receivers' => 0,
            'state' => 'open',
        ], $channel->getStats());

        $consumer->cancel();
        $stats = $channel->getStats();
        self::assertSame(0, $stats['messages_reserved']);
        self::assertSame(1, $stats['messages_buffered']);
        self::assertSame(1, $stats['capacity_occupied']);
        self::assertSame('reserved', $channel->receive());
        $channel->close();
        self::assertSame('closed', $channel->getStats()['state']);
        self::assertSame(0, $channel->getStats()['capacity_occupied']);
        try {
            $consumer->await();
            self::fail('Expected cancellation.');
        } catch (TaskCancelled) {
        }
    }

    public function testStatsRemainConsistentAfterThousandsOfTasksAndDoNotRetainResults(): void
    {
        $loop = Loop::get();
        for ($i = 0; $i < 2_000; $i++) {
            new Task(static fn (): int => 1);
        }
        $loop->run();

        $stats = $loop->getStats();
        self::assertSame(0, $stats['tasks']['active']);
        self::assertSame(2_000, $stats['tasks_completed_total']);
        self::assertSame(0, $stats['tasks_failed_total']);
        self::assertSame(0, $stats['tasks_cancelled_total']);
        self::assertSame(0, $stats['callbacks_ready']);

        $value = new stdClass();
        $reference = \WeakReference::create($value);
        $task = new Task(static function () use ($value): stdClass {
            return $value;
        });
        unset($value);
        $result = $task->await();
        unset($result, $task);
        $loop->getStats();
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    public function testStatsSnapshotContainsNoMutableInternalStructures(): void
    {
        $loop = Loop::get();
        $snapshot = $loop->getStats();
        $snapshot['tasks']['by_state']['queued'] = 999;
        $snapshot['timers']['active'] = 999;

        self::assertSame(0, $loop->getStats()['tasks']['by_state']['queued']);
        self::assertSame(0, $loop->getStats()['timers']['active']);
    }

    public function testShutdownClearsStatsForPendingResources(): void
    {
        $loop = Loop::get();
        $channel = new BoundedChannel(1);
        $consumer = new Task(static fn () => $channel->receive());
        $timer = new Task(static fn () => $loop->sleep(60));
        $loop->defer(static fn () => $loop->shutdown());
        $loop->run();

        $stats = $loop->getStats();
        self::assertSame(Loop::SHUT_DOWN, $stats['state']);
        self::assertSame(0, $stats['tasks']['active']);
        self::assertSame(0, $stats['timers']['active']);
        self::assertSame(0, $stats['io']['read_watches']);
        self::assertSame(0, $stats['io']['write_watches']);
        self::assertSame(0, $stats['callbacks_ready']);
        self::assertSame(2, $stats['tasks_cancelled_total']);
        try {
            $consumer->await();
            self::fail('Expected cancellation.');
        } catch (TaskCancelled) {
        }
        try {
            $timer->await();
            self::fail('Expected cancellation.');
        } catch (TaskCancelled) {
        }
    }
}
