<?php

declare(strict_types=1);

use Omegaalfa\Loop\IoDriver;
use Omegaalfa\Loop\IoEvent;
use Omegaalfa\Loop\IoTimeoutException;
use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\PollDriver;
use Omegaalfa\Loop\StreamClosedException;
use Omegaalfa\Loop\StreamSelectDriver;
use Omegaalfa\Loop\Task;
use Omegaalfa\Loop\Timer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type EventSnapshot list<array{string, int, class-string<Throwable>|null}>
 */
final class DriverLifecycleRegressionTest extends TestCase
{
    /** @var list<resource> */
    private array $streams = [];
    private ?IoDriver $driver = null;

    protected function tearDown(): void
    {
        $this->driver?->clear();
        foreach ($this->streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
        parent::tearDown();
    }

    /** @return iterable<string, array{'select'|'poll', 'read'|'write'}> */
    public static function operations(): iterable
    {
        foreach (['select', 'poll'] as $backend) {
            foreach (['read', 'write'] as $operation) {
                yield "$backend/$operation" => [$backend, $operation];
            }
        }
    }

    /** @return iterable<string, array{'select'|'poll'}> */
    public static function backends(): iterable
    {
        yield 'select' => ['select'];
        yield 'poll' => ['poll'];
    }

    private function driver(string $backend): IoDriver
    {
        if ($backend === 'poll' && !PollDriver::isAvailable()) {
            self::markTestSkipped('Native Io\\Poll is unavailable.');
        }
        return $this->driver = $backend === 'poll' ? new PollDriver() : new StreamSelectDriver();
    }

    #[DataProvider('operations')]
    public function testCloseThenPartialRemovalPreservesOtherTerminalNotification(string $backend, string $operation): void
    {
        $driver = $this->driver($backend);
        [$stream] = $this->socketPair();
        $id = (int)$stream;
        $driver->registerRead($id, 11, $stream);
        $driver->registerWrite($id, 22, $stream);
        fclose($stream);

        // A stale cancellation cannot remove the current generation.
        $driver->removeRead($id, 10);
        $driver->removeWrite($id, 21);
        $driver->{$operation === 'read' ? 'removeRead' : 'removeWrite'}($id, $operation === 'read' ? 11 : 22);
        $events = $driver->wait(0);
        self::assertCount(1, $events);
        self::assertSame($id, $events[0]->streamId);
        self::assertSame($operation === 'read' ? 'write' : 'read', $events[0]->operation);
        self::assertSame($operation === 'read' ? 22 : 11, $events[0]->generation);
        self::assertInstanceOf(StreamClosedException::class, $events[0]->error);
        self::assertSame([], $driver->wait(0));
        $driver->removeRead($id, 11);
        $driver->removeWrite($id, 22);
        self::assertSame([], $driver->wait(0));
    }

    #[DataProvider('operations')]
    public function testCancellationAfterLocalCloseRetainsCompanionWait(string $backend, string $operation): void
    {
        $this->closedSharedWait($backend, $operation, false);
    }

    #[DataProvider('operations')]
    public function testTimeoutAfterLocalCloseRetainsCompanionWait(string $backend, string $operation): void
    {
        $this->closedSharedWait($backend, $operation, true);
    }

    private function closedSharedWait(string $backend, string $operation, bool $timeout): void
    {
        (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
        $driver = $this->driver($backend);
        $loop = Loop::get($driver);
        [$stream] = $this->socketPair();
        $method = $operation === 'read' ? 'waitReadable' : 'waitWritable';
        $otherMethod = $operation === 'read' ? 'waitWritable' : 'waitReadable';
        $task = new Task(static function () use ($loop, $stream, $method, $timeout): string {
            try {
                $loop->$method($stream, $timeout ? 0 : null);
            } catch (IoTimeoutException) {
                return 'timeout';
            }
            return 'ready';
        });
        $companion = new Task(static function () use ($loop, $stream, $otherMethod): string {
            try {
                $loop->$otherMethod($stream);
            } catch (StreamClosedException) {
                return 'closed';
            }
            return 'ready';
        });
        // Runs after both tasks register, before timer expiry or I/O dispatch.
        $loop->defer(static function () use ($stream, $task, $timeout): void {
            fclose($stream);
            if (!$timeout) {
                self::assertTrue($task->cancel());
            }
        });
        $loop->run();
        self::assertSame('closed', $companion->await());
        if ($timeout) {
            self::assertSame('timeout', $task->await());
        } else {
            self::assertSame(Task::CANCELLED, $task->getState());
        }
        self::assertSame([], $driver->wait(0));
        foreach (['readers', 'writers', 'fiberWaits'] as $property) {
            $waits = (new ReflectionProperty(Loop::class, $property))->getValue($loop);
            self::assertIsIterable($waits);
            self::assertCount(0, $waits);
        }
        $timers = (new ReflectionProperty(Loop::class, 'timers'))->getValue($loop);
        self::assertInstanceOf(Timer::class, $timers);
        self::assertSame(0, $timers->count());
    }

    /** @return iterable<string, array{'select'|'poll', 'buffered'|'eof'|'reset'|'reset-tail'}> */
    public static function disconnects(): iterable
    {
        foreach (['select', 'poll'] as $backend) {
            foreach (['buffered', 'eof', 'reset', 'reset-tail'] as $scenario) {
                yield "$backend/$scenario" => [$backend, $scenario];
            }
        }
    }

    #[DataProvider('disconnects')]
    public function testDisconnectReadinessAllowsReadAndMatchesSelect(string $backend, string $scenario): void
    {
        $expected = $this->disconnectSnapshot(new StreamSelectDriver(), $scenario);
        $actual = $this->disconnectSnapshot($this->driver($backend), $scenario);
        self::assertSame($expected, $actual);
        self::assertSame($scenario === 'buffered' || $scenario === 'reset-tail' ? ['read'] : ['read', 'write'], array_column($actual['events'], 0));
        self::assertSame(array_fill(0, count($actual['events']), null), array_column($actual['events'], 2));
        self::assertSame([['write', 22, null]], $actual['writeEvents']);
        self::assertSame(str_contains($scenario, 'tail') || $scenario === 'buffered' ? 'tail' : '', $actual['data']);
        self::assertSame([['read', 33, null]], $actual['eofEvents']);
        self::assertSame('', $actual['eofData']);
        self::assertTrue($actual['eof']);
    }

    /**
     * @return array{events: EventSnapshot, data: string, writeEvents: EventSnapshot, eofEvents: EventSnapshot, eofData: string, eof: bool}
     */
    private function disconnectSnapshot(IoDriver $driver, string $scenario): array
    {
        $reset = str_starts_with($scenario, 'reset');
        [$stream, $peer] = $reset ? $this->tcpPair() : $this->socketPair();
        $id = (int)$stream;
        $driver->registerRead($id, 11, $stream);
        $driver->registerWrite($id, 22, $stream);
        if ($scenario === 'buffered' || $scenario === 'reset-tail') {
            self::assertSame(8, fwrite($peer, 'headtail'));
            $read = [$stream];
            $write = $except = null;
            self::assertSame(1, stream_select($read, $write, $except, 1));
            self::assertSame('head', fread($stream, 4));
            self::assertSame(4, stream_get_meta_data($stream)['unread_bytes']);
        }
        if ($reset) {
            if (!extension_loaded('sockets')) {
                self::markTestSkipped('TCP reset fixture requires sockets.');
            }
            $socket = socket_import_stream($peer);
            self::assertNotFalse($socket);
            self::assertTrue(socket_set_option($socket, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]));
        }
        fclose($peer);
        try {
            $events = $this->eventSnapshot($driver->wait(1_000_000_000));
            // Peer disconnect is readiness; fread owns EOF/reset reporting.
            $data = $this->readAfterDisconnect($stream);
            $driver->removeRead($id, 11);
            $writeEvents = $this->eventSnapshot($driver->wait(1_000_000_000));
            $driver->removeWrite($id, 22);
            $driver->registerRead($id, 33, $stream);
            $eofEvents = $this->eventSnapshot($driver->wait(1_000_000_000));
            $eofData = $this->readAfterDisconnect($stream);
            return ['events' => $events, 'data' => $data, 'writeEvents' => $writeEvents, 'eofEvents' => $eofEvents, 'eofData' => $eofData, 'eof' => feof($stream)];
        } finally {
            $driver->clear();
        }
    }

    /** @param resource $stream */
    private function readAfterDisconnect($stream): string
    {
        set_error_handler(static fn (int $severity): bool => $severity === E_NOTICE || $severity === E_WARNING);
        try {
            return (string)fread($stream, 8192);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param list<IoEvent> $events
     * @return EventSnapshot
     */
    private function eventSnapshot(array $events): array
    {
        $snapshot = array_map(static fn (IoEvent $event): array => [$event->operation, $event->generation, $event->error === null ? null : $event->error::class], $events);
        sort($snapshot);
        return $snapshot;
    }

    #[DataProvider('operations')]
    public function testReplacementGenerationSurvivesStaleRemoval(string $backend, string $operation): void
    {
        $driver = $this->driver($backend);
        [$stream, $peer] = $this->socketPair();
        $id = (int)$stream;
        $register = $operation === 'read' ? 'registerRead' : 'registerWrite';
        $remove = $operation === 'read' ? 'removeRead' : 'removeWrite';
        $driver->$register($id, 1, $stream);
        $driver->$register($id, 2, $stream);
        $driver->$remove($id, 1);
        self::assertSame(1, fwrite($peer, 'x'));
        self::assertSame([[$operation, 2, null]], $this->eventSnapshot($driver->wait(0)));
        $driver->$remove($id, 2);
        self::assertSame([], $driver->wait(0));
        self::assertIsResource($stream);
    }

    #[DataProvider('backends')]
    public function testReadAndWriteInterestsRemainIndependentOnOneReadyStream(string $backend): void
    {
        $driver = $this->driver($backend);
        [$stream, $peer] = $this->socketPair();
        $id = (int)$stream;

        $driver->registerRead($id, 11, $stream);
        $driver->registerWrite($id, 22, $stream);
        self::assertSame(1, fwrite($peer, 'x'));

        self::assertSame(
            [['read', 11, null], ['write', 22, null]],
            $this->eventSnapshot($driver->wait(0)),
        );

        $driver->removeRead($id, 11);
        $driver->removeWrite($id, 22);
        self::assertSame([], $driver->wait(0));
    }

    #[DataProvider('backends')]
    public function testNonBlockingEmptyWaitReturnsWithoutEvents(string $backend): void
    {
        $driver = $this->driver($backend);

        self::assertSame([], $driver->wait(0));
    }

    #[DataProvider('backends')]
    public function testClosedSharedRegistrationReportsBothTerminalErrors(string $backend): void
    {
        $driver = $this->driver($backend);
        [$stream] = $this->socketPair();
        $id = (int)$stream;
        $driver->registerRead($id, 11, $stream);
        $driver->registerWrite($id, 22, $stream);
        fclose($stream);

        self::assertSame(
            [
                ['read', 11, StreamClosedException::class],
                ['write', 22, StreamClosedException::class],
            ],
            $this->eventSnapshot($driver->wait(0)),
        );
        self::assertSame([], $driver->wait(0));
    }

    /** @return array{resource, resource} */
    private function socketPair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        return $this->track([$pair[0], $pair[1]]);
    }

    /** @return array{resource, resource} */
    private function tcpPair(): array
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $this->streams[] = $listener;
        $client = stream_socket_client('tcp://' . stream_socket_get_name($listener, false));
        self::assertIsResource($client);
        $peer = stream_socket_accept($listener, 1);
        self::assertIsResource($peer);
        fclose($listener);
        return $this->track([$client, $peer]);
    }

    /**
     * @param array{resource, resource} $streams
     * @return array{resource, resource}
     */
    private function track(array $streams): array
    {
        foreach ($streams as $stream) {
            self::assertTrue(stream_set_blocking($stream, false));
            $this->streams[] = $stream;
        }
        return $streams;
    }
}
