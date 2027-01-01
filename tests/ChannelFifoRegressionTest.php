<?php

declare(strict_types=1);

use Omegaalfa\Loop\BoundedChannel;
use Omegaalfa\Loop\ChannelClosedException;
use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\Task;
use Omegaalfa\Loop\TaskCancelled;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChannelFifoRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
    }

    /** @return iterable<string, array{array{int, int}, string}> */
    public static function cancellationOrders(): iterable
    {
        foreach (['open', 'close-before', 'close-after'] as $lifecycle) {
            yield $lifecycle . '-forward' => [[0, 1], $lifecycle];
            yield $lifecycle . '-reverse' => [[1, 0], $lifecycle];
        }
    }

    /** @param array{int, int} $order */
    #[DataProvider('cancellationOrders')]
    public function testCancelledReservationsPrecedeLaterBufferedMessages(array $order, string $lifecycle): void
    {
        $channel = new BoundedChannel(4);
        $receivers = $this->waitingReceivers($channel, 2);
        $values = [null, new stdClass(), 'later', new stdClass()];
        foreach ($values as $value) {
            $channel->send($value);
        }
        self::assertSame(2, $channel->getStats()['messages_reserved']);
        self::assertSame(2, $channel->getQueueDepth());
        if ($lifecycle === 'close-before') {
            $channel->close();
        }

        $receivers[$order[0]]->cancel();
        self::assertSame(4, $channel->getStats()['capacity_occupied']);
        self::assertSame(0, $channel->getStats()['capacity_available']);
        $receivers[$order[1]]->cancel();
        if ($lifecycle === 'close-after') {
            $channel->close();
        }
        Loop::get()->run();

        foreach ($receivers as $receiver) {
            $this->assertCancelled($receiver);
        }
        self::assertSame(0, $channel->getStats()['messages_reserved']);
        self::assertSame(4, $channel->getQueueDepth());
        $actual = [];
        for ($i = 0; $i < count($values); $i++) {
            $actual[] = $channel->receive();
        }
        self::assertSame($values, $actual);
        self::assertSame(0, $channel->getStats()['capacity_occupied']);
        self::assertSame(0, $channel->getWaitingReceivers());
        self::assertSame(0, $channel->getWaitingSenders());
        $channel->close();
        $this->expectException(ChannelClosedException::class);
        $channel->receive();
    }

    public function testShutdownRestoresMultipleReservationsAheadOfBufferedMessages(): void
    {
        $channel = new BoundedChannel(4);
        $receivers = $this->waitingReceivers($channel, 2);
        $values = [null, new stdClass(), 'later', new stdClass()];
        foreach ($values as $value) {
            $channel->send($value);
        }
        self::assertSame(2, $channel->getStats()['messages_reserved']);
        Loop::get()->shutdown();

        self::assertSame(Loop::SHUT_DOWN, Loop::get()->getState());
        foreach ($receivers as $receiver) {
            $this->assertCancelled($receiver);
        }
        self::assertSame(0, $channel->getStats()['messages_reserved']);
        self::assertSame(4, $channel->getStats()['capacity_occupied']);
        self::assertSame($values, [$channel->receive(), $channel->receive(), $channel->receive(), $channel->receive()]);
        self::assertSame(0, $channel->getStats()['capacity_occupied']);
    }

    public function testRepeatedReservationKeepsOriginalPositionOnCancellation(): void
    {
        $channel = new BoundedChannel(3);
        $receivers = $this->waitingReceivers($channel, 3);
        $channel->send('A');
        $channel->send('B');
        $receivers[0]->cancel(); // A is immediately reserved for receiver 2.
        $channel->send('C');
        $receivers[2]->cancel();
        $receivers[1]->cancel();
        Loop::get()->run();

        foreach ($receivers as $receiver) {
            $this->assertCancelled($receiver);
        }
        self::assertSame(['A', 'B', 'C'], [$channel->receive(), $channel->receive(), $channel->receive()]);
        self::assertSame(0, $channel->getStats()['capacity_occupied']);
    }

    public function testRestorationDoesNotReleaseCapacityToBlockedSender(): void
    {
        $channel = new BoundedChannel(3);
        $receivers = $this->waitingReceivers($channel, 2);
        foreach (['A', 'B', 'C'] as $value) {
            $channel->send($value);
        }
        $receivers[0]->cancel();
        $receivers[1]->cancel();
        $sender = new Task(static fn () => $channel->send('D'));
        Loop::get()->run(static fn (): bool => $channel->getWaitingSenders() === 1);
        self::assertSame(3, $channel->getStats()['capacity_occupied']);
        self::assertSame(0, $channel->getStats()['capacity_available']);
        $actual = [$channel->receive()];
        self::assertSame(0, $channel->getWaitingSenders());
        self::assertSame(3, $channel->getStats()['capacity_occupied']);
        Loop::get()->run();
        $sender->await();
        foreach ($receivers as $receiver) {
            $this->assertCancelled($receiver);
        }
        $actual[] = $channel->receive();
        $actual[] = $channel->receive();
        $actual[] = $channel->receive();
        self::assertSame(['A', 'B', 'C', 'D'], $actual);
        self::assertSame(0, $channel->getStats()['capacity_occupied']);
    }

    /** @return list<Task> */
    private function waitingReceivers(BoundedChannel $channel, int $count): array
    {
        $receivers = [];
        for ($i = 0; $i < $count; $i++) {
            $receivers[] = new Task(static fn () => $channel->receive());
        }
        Loop::get()->run(static fn (): bool => $channel->getWaitingReceivers() === $count);
        self::assertSame($count, $channel->getWaitingReceivers());
        return $receivers;
    }

    private function assertCancelled(Task $task): void
    {
        self::assertSame(Task::CANCELLED, $task->getState());
        try {
            $task->await();
            self::fail('Expected cancellation.');
        } catch (TaskCancelled) {
        }
    }
}
