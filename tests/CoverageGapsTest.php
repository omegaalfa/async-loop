<?php

declare(strict_types=1);

use Omegaalfa\Loop\Loop;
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
        self::assertIsArray($pair);
        [$reader, $writer] = $pair;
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

            return await($readTask);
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

        $foreignFiber = new Fiber(static fn () => null);
        $this->expectException(LogicException::class);
        $loop->resumeFiber($foreignFiber);
    }

    public function testSemaphoreRejectsNonPositiveCapacity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Semaphore(0);
    }

    public function testTimerLegacyExtractReturnsTheExpectedTuple(): void
    {
        $timer = new Timer();
        $callback = static fn (): null => null;
        $timer->insert([123, 7, $callback]);

        self::assertSame([123, 7, $callback], $timer->extract());
        self::assertTrue($timer->isEmpty());
    }

    public function testTimerRemovalKeepsUnmatchedCallbacksAndRejectsInvalidEntries(): void
    {
        $timer = new Timer();
        $removed = static fn (): null => null;
        $kept = static fn (): null => null;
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
        $first = $timer->schedule(10, 1, static fn (): null => null);
        $retained = static fn (): null => null;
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
        $removedNode = $timer->schedule(10, 1, static fn (): null => null);
        $callback = static fn (): null => null;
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
            $driver->registerRead(1, 1, null);
            self::fail('Expected an invalid stream to be rejected.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('I/O waits require an open stream resource.', $error->getMessage());
        }

        try {
            $driver->registerWrite(1, 1, 123);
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
}
