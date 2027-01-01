<?php

declare(strict_types=1);

use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\PollDriver;
use Omegaalfa\Loop\Semaphore;
use Omegaalfa\Loop\StreamSelectDriver;
use Omegaalfa\Loop\StreamClosedException;
use Omegaalfa\Loop\StreamSelectException;
use Omegaalfa\Loop\Task;
use Omegaalfa\Loop\Timer;
use Omegaalfa\Loop\TimerNode;
use PHPUnit\Framework\TestCase;

use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\await;
use function Omegaalfa\Loop\pause;
use function Omegaalfa\Loop\readable;
use function Omegaalfa\Loop\run;
use function Omegaalfa\Loop\writable;

final class CoverageGapsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
    }

    public function testFunctionalHelpersComposePauseAwaitAndNonBlockingIo(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false || !isset($pair[0], $pair[1]) || !is_resource($pair[0]) || !is_resource($pair[1])) {
            self::fail('Unable to create a socket pair.');
        }
        [$reader, $writer] = [$pair[0], $pair[1]];
        stream_set_blocking($reader, false);
        stream_set_blocking($writer, false);

        $readTask = async(static function () use ($reader): string {
            readable($reader);

            return (string) fread($reader, 1);
        });
        $writeTask = async(static function () use ($writer): void {
            writable($writer);
            fwrite($writer, 'x');
        });

        $result = run(static function () use ($readTask, $writeTask): string {
            pause();
            await($writeTask);

            $value = await($readTask);
            self::assertIsString($value);
            return $value;
        });

        self::assertSame('x', $result);
        self::assertSame(Task::COMPLETED, $writeTask->getState());
        self::assertSame(Task::COMPLETED, $readTask->getState());
        fclose($reader);
        fclose($writer);
    }

    public function testResumeFiberResumesOnlyALoopOwnedSuspendedTask(): void
    {
        $loop = Loop::get();
        $task = async(static function (): string {
            Fiber::suspend();

            return 'resumed';
        });
        $loop->defer(static fn () => $loop->stop());
        $loop->run();

        self::assertSame(Task::SUSPENDED, $task->getState());
        $loop->resumeFiber($task->getFiber());
        self::assertSame('resumed', $task->await());

        $foreignFiber = new Fiber(static function (): void {
            Fiber::suspend();
        });
        $this->expectException(LogicException::class);
        (new ReflectionMethod($loop, 'resumeFiber'))->invoke($loop, $foreignFiber);
    }

    public function testSemaphoreRejectsNonPositiveCapacity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Semaphore(0);
    }

    public function testTimerLegacyExtractReturnsTheExpectedTuple(): void
    {
        $timer = new Timer();
        $callback = static fn (): mixed => null;
        $timer->insert([123, 7, $callback]);

        self::assertSame([123, 7, $callback], $timer->extract());
        self::assertTrue($timer->isEmpty());
    }

    public function testTimerRemovalKeepsUnmatchedCallbacksAndRejectsInvalidEntries(): void
    {
        $timer = new Timer();
        $removed = static fn (): mixed => null;
        $kept = static fn (): mixed => null;
        $timer->insert([10, 1, $removed]);
        $timer->insert([20, 2, $kept]);
        $timer->removeCallback($removed);

        self::assertSame([20, 2, $kept], $timer->top());
        self::assertSame([20, 2, $kept], $timer->extract());
        self::assertTrue($timer->isEmpty());

        try {
            $timer->insert([1, 2]);
            self::fail('Expected an invalid legacy entry to be rejected.');
        } catch (InvalidArgumentException) {
        }

        $inactiveNode = new TimerNode(1, 1, null);
        $inactiveNode->active = false;
        try {
            $timer->insert($inactiveNode);
            self::fail('Expected an inactive timer node to be rejected.');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(\UnderflowException::class);
        $timer->top();
    }

    public function testTimerHeapDiscardsTombstonesAndRejectsEmptyExtraction(): void
    {
        $timer = new Timer();
        $first = $timer->schedule(10, 1, static fn (): mixed => null);
        $retained = static fn (): mixed => null;
        $timer->schedule(20, 2, $retained);
        $timer->schedule(30, 3, $retained);
        self::assertTrue($timer->remove($first));

        self::assertSame(20, $timer->peekNext()?->at);
        // removeCallback drains stale heap nodes while rebuilding the rest.
        $timer->removeCallback($retained);
        self::assertTrue($timer->isEmpty());

        $this->expectException(\UnderflowException::class);
        $timer->extractNext();
    }

    public function testCallbackRemovalAlsoDiscardsAnUnvisitedTombstone(): void
    {
        $timer = new Timer();
        $removedNode = $timer->schedule(10, 1, static fn (): mixed => null);
        $callback = static fn (): mixed => null;
        $timer->schedule(20, 2, $callback);
        $timer->schedule(30, 3, $callback);
        self::assertTrue($timer->remove($removedNode));

        $timer->removeCallback($callback);

        self::assertSame(0, count($timer));
        self::assertSame(0, $timer->getTombstoneCount());
    }

    public function testStreamDriverRejectsInvalidRegistrations(): void
    {
        $driver = new StreamSelectDriver();
        try {
            (new ReflectionMethod($driver, 'registerRead'))->invoke($driver, 1, 1, null);
            self::fail('Expected an invalid stream to be rejected.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('I/O waits require an open stream resource.', $error->getMessage());
        }

        try {
            (new ReflectionMethod($driver, 'registerWrite'))->invoke($driver, 1, 1, 123);
            self::fail('Expected an invalid stream value to be rejected.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('I/O waits require an open stream resource.', $error->getMessage());
        }
    }

    public function testStreamSelectInterruptionClassifierRecognizesPlatformWarnings(): void
    {
        $driver = new StreamSelectDriver();
        $method = new ReflectionMethod($driver, 'wasInterrupted');

        self::assertTrue($method->invoke($driver, 'stream_select(): interrupted system call'));
        self::assertTrue($method->invoke($driver, 'stream_select(): interrupted by signal'));
        self::assertFalse($method->invoke($driver, null));
        self::assertFalse($method->invoke($driver, 'stream_select(): bad descriptor'));
    }

    public function testStreamSelectWaitHandlesEmptyAndClosedRegistrations(): void
    {
        $driver = new StreamSelectDriver();
        self::assertSame([], $driver->wait(1_000_000));

        $read = fopen('php://temp', 'r+');
        $write = fopen('php://temp', 'r+');
        self::assertIsResource($read);
        self::assertIsResource($write);
        $readId = (int) $read;
        $writeId = (int) $write;
        $driver->registerRead($readId, 10, $read);
        $driver->registerWrite($writeId, 11, $write);
        fclose($read);
        fclose($write);

        $events = $driver->wait(0);

        self::assertCount(2, $events);
        self::assertInstanceOf(StreamClosedException::class, $events[0]->error);
        self::assertInstanceOf(StreamClosedException::class, $events[1]->error);
        $driver->clear();
        self::assertSame([], $driver->wait(0));
    }

    public function testStreamSelectReportsNonSelectableStreamWarnings(): void
    {
        $driver = new StreamSelectDriver();
        $stream = fopen('php://memory', 'r');
        self::assertIsResource($stream);
        $driver->registerRead((int) $stream, 1, $stream);

        try {
            $driver->wait(0);
            self::fail('Expected stream_select() to reject a non-selectable stream.');
        } catch (StreamSelectException $error) {
            self::assertStringContainsString('stream_select', $error->getMessage());
        } finally {
            fclose($stream);
            $driver->clear();
        }
    }

    public function testStreamSelectUsesAnIndefiniteTimeoutForARegisteredWritableStream(): void
    {
        $driver = new StreamSelectDriver();
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false || !isset($pair[0], $pair[1]) || !is_resource($pair[0]) || !is_resource($pair[1])) {
            self::fail('Unable to create a socket pair.');
        }

        $driver->registerWrite((int) $pair[0], 1, $pair[0]);
        $events = $driver->wait(null);

        self::assertCount(1, $events);
        self::assertSame('write', $events[0]->operation);
        fclose($pair[0]);
        fclose($pair[1]);
    }

    public function testStreamSelectSleepsForAPositiveFiniteTimeoutWithoutWatches(): void
    {
        $driver = new StreamSelectDriver();
        $started = hrtime(true);

        self::assertSame([], $driver->wait(20_000_000));

        $elapsed = hrtime(true) - $started;
        self::assertGreaterThanOrEqual(15_000_000, $elapsed);
        self::assertLessThan(200_000_000, $elapsed);
    }

    public function testPollDriverRejectsNonStreamRegistrations(): void
    {
        if (!PollDriver::isAvailable()) {
            self::markTestSkipped('The native poll backend is unavailable.');
        }

        $driver = new PollDriver();
        $this->expectException(InvalidArgumentException::class);
        (new ReflectionMethod($driver, 'registerRead'))->invoke($driver, 1, 1, null);
    }

    public function testNativePollWatchTracksEachInterestCombination(): void
    {
        if (!PollDriver::isAvailable()) {
            self::markTestSkipped('The native poll backend is unavailable.');
        }

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false || !isset($pair[0], $pair[1]) || !is_resource($pair[0]) || !is_resource($pair[1])) {
            self::fail('Unable to create a socket pair.');
        }
        [$stream, $peer] = $pair;
        stream_set_blocking($stream, false);
        $context = new \Io\Poll\Context();
        $watcher = $context->add(new \StreamPollHandle($stream), [\Io\Poll\Event::Read], 7);
        $watch = new \Omegaalfa\Loop\PollWatch($watcher, $stream);

        self::assertSame([], $watch->events());
        $watch->setGeneration(\Io\Poll\Event::Read, 11);
        self::assertSame([\Io\Poll\Event::Read], $watch->events());
        self::assertSame(11, $watch->generation(\Io\Poll\Event::Read));
        $watch->setGeneration(\Io\Poll\Event::Write, 12);
        self::assertSame([\Io\Poll\Event::Read, \Io\Poll\Event::Write], $watch->events());
        self::assertFalse($watch->isIdle());
        $watch->setGeneration(\Io\Poll\Event::Read, null);
        self::assertSame([\Io\Poll\Event::Write], $watch->events());
        $watch->setGeneration(\Io\Poll\Event::Write, null);
        self::assertTrue($watch->isIdle());
        self::assertSame([], $watch->events());
        fclose($stream);
        fclose($peer);
    }
}
