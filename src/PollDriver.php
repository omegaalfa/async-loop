<?php

declare(strict_types=1);

namespace Omegaalfa\Loop;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedPollWaitException;
use Io\Poll\PollException;
use Io\Poll\Watcher;
use StreamPollHandle;
use Time\Duration;

/**
 * PHP 8.6 polling backend (Io\Poll).
 *
 * One native watcher per stream, shared by read and write waits, because a
 * poll context rejects duplicate handles. The stream id travels as the
 * watcher's user data, so wait() resolves a ready watcher with one array
 * lookup instead of getHandle()->getStream() + cast.
 */
final class PollDriver implements IoDriver
{
    /** Largest value Time\Duration accepts (~292 years); above it, TimeException. */
    private const MAX_TIMEOUT_NS = 9_223_372_035_999_999_999;
    /** Reused for the very common non-blocking poll path. */
    private static ?Duration $zeroTimeout = null;
    /** @var array<int, PollWatch> */
    private array $watches = [];

    public function __construct(
        private readonly Context $context = new Context(),
    ) {
    }

    public static function isAvailable(): bool
    {
        // Internal classes: skip the userland autoloader.
        return class_exists(Context::class, false)
            && class_exists(StreamPollHandle::class, false)
            && class_exists(Duration::class, false);
    }

    public function registerRead(int $streamId, int $generation, $stream): void
    {
        $this->register($streamId, $generation, $stream, Event::Read);
    }

    private function register(int $streamId, int $generation, mixed $stream, Event $event): void
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new \InvalidArgumentException('I/O waits require an open stream resource.');
        }

        $watch = $this->watches[$streamId] ?? null;

        if ($watch === null) {
            $watch = new PollWatch(
                $this->context->add(new StreamPollHandle($stream), [$event], $streamId),
                $stream,
            );
            $watch->setGeneration($event, $generation);
            $this->watches[$streamId] = $watch;
            return;
        }

        $before = $watch->events();
        $watch->setGeneration($event, $generation);

        // A new generation for an interest already registered needs no syscall.
        if ($watch->events() !== $before) {
            $watch->watcher->modifyEvents($watch->events());
        }
    }

    public function registerWrite(int $streamId, int $generation, $stream): void
    {
        $this->register($streamId, $generation, $stream, Event::Write);
    }

    public function removeRead(int $streamId, int $generation): void
    {
        $this->remove($streamId, $generation, Event::Read);
    }

    private function remove(int $streamId, int $generation, Event $event): void
    {
        $watch = $this->watches[$streamId] ?? null;
        if ($watch?->generation($event) !== $generation) {
            return;
        }

        $watch->setGeneration($event, null);
        $this->syncOrDrop($streamId, $watch);
    }

    private function syncOrDrop(int $streamId, PollWatch $watch): void
    {
        if ($watch->isIdle()) {
            unset($this->watches[$streamId]);
            self::detach($watch->watcher);
            return;
        }

        // Closing a stream deactivates its native watcher immediately. Keep
        // the remaining generation so reapClosedStreams() can notify it.
        if ($watch->watcher->isActive()) {
            $watch->watcher->modifyEvents($watch->events());
        }
    }

    private static function detach(Watcher $watcher): void
    {
        // The context may already have dropped it (closed stream, OneShot…);
        // remove() on an inactive watcher throws InactiveWatcherException.
        if ($watcher->isActive()) {
            $watcher->remove();
        }
    }

    public function removeWrite(int $streamId, int $generation): void
    {
        $this->remove($streamId, $generation, Event::Write);
    }

    /** @return list<IoEvent> */
    public function wait(?int $timeoutNs): array
    {
        if ($timeoutNs === 0 && $this->watches === []) {
            return [];
        }

        $events = $this->reapClosedStreams();
        if ($events !== []) {
            return $events;
        }

        try {
            $ready = $this->context->wait(
                $this->durationFor($timeoutNs),
            );
        } catch (PollException $error) {
            if (
                $error instanceof FailedPollWaitException
                && $error->getCode() === FailedPollWaitException::ERROR_INTERRUPTED
            ) {
                // Let the scheduler run signal work and recompute the wait from existing deadlines.
                return [];
            }

            throw new StreamSelectException('Io\\Poll wait failed: ' . $error->getMessage(), 0, $error);
        }

        foreach ($ready as $watcher) {
            $streamId = $watcher->getData();
            if (!is_int($streamId)) {
                continue;
            }
            $watch = $this->watches[$streamId] ?? null;

            // Also guards against a stale watcher for a reused stream id.
            if ($watch?->watcher !== $watcher) {
                continue;
            }

            $this->dispatch($streamId, $watch, $watcher, $events);
        }

        return $events;
    }

    /** @return list<IoEvent> */
    private function reapClosedStreams(): array
    {
        $events = [];
        foreach ($this->watches as $streamId => $watch) {
            if (!is_resource($watch->stream)) {
                $this->fail(
                    $streamId,
                    $watch,
                    $events,
                    static fn (string $op): string => sprintf(
                        'Stream closed while waiting for %s.',
                        $op === 'read' ? 'readability' : 'writability',
                    ),
                );
            }
        }
        return $events;
    }

    /**
     * Fails every pending wait on the stream and drops its watcher.
     *
     * @param list<IoEvent> $events
     * @param \Closure(string): string $message
     */
    private function fail(int $streamId, PollWatch $watch, array &$events, \Closure $message): void
    {
        if ($watch->read !== null) {
            $events[] = new IoEvent($streamId, $watch->read, 'read', new StreamClosedException($message('read')));
        }
        if ($watch->write !== null) {
            $events[] = new IoEvent($streamId, $watch->write, 'write', new StreamClosedException($message('write')));
        }

        unset($this->watches[$streamId]);
        self::detach($watch->watcher);
    }

    private static function durationFor(?int $timeoutNs): ?Duration
    {
        if ($timeoutNs === null) {
            return null;
        }

        if ($timeoutNs === 0) {
            return self::$zeroTimeout ??= Duration::fromNanoseconds(0);
        }

        return Duration::fromNanoseconds(clamp($timeoutNs, 0, self::MAX_TIMEOUT_NS));
    }

    /** @param list<IoEvent> $events */
    private function dispatch(int $streamId, PollWatch $watch, Watcher $watcher, array &$events): void
    {
        $disconnected = $watcher->hasTriggered(Event::Error) || $watcher->hasTriggered(Event::HangUp);

        // Match stream_select(): peer disconnect is readiness, allowing fread()
        // to drain buffered data and report EOF/reset itself.
        if ($watch->read !== null && ($disconnected || $watcher->hasTriggered(Event::Read))) {
            $events[] = new IoEvent($streamId, $watch->read, 'read');
        }

        // Writability likewise permits an attempt; it does not promise that
        // the peer will accept data. Only a locally closed resource fails here.
        if ($watch->write !== null && ($disconnected || $watcher->hasTriggered(Event::Write))) {
            $events[] = new IoEvent($streamId, $watch->write, 'write');
        }
    }

    public function clear(): void
    {
        foreach ($this->watches as $watch) {
            self::detach($watch->watcher);
        }
        $this->watches = [];
    }
}
