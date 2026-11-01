<?php

declare(strict_types=1);

use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\Task;
use PHPUnit\Framework\TestCase;
use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\awaitAll;
use function Omegaalfa\Loop\delay;

final class AwaitAllTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
    }

    public function testEmptyGroupReturnsImmediately(): void
    {
        self::assertSame([], awaitAll());
        self::assertSame(0, Loop::get()->getStats()['cycles']);
    }

    public function testPreservesNamedKeysAndArgumentOrder(): void
    {
        $slow = async(static function (): string {
            delay(0.003);

            return 'slow';
        });
        $fast = async(static function (): string {
            delay(0.001);

            return 'fast';
        });

        $results = awaitAll(later: $slow, earlier: $fast);

        self::assertSame(['later', 'earlier'], array_keys($results));
        self::assertSame(['later' => 'slow', 'earlier' => 'fast'], $results);
        self::assertSame(Task::COMPLETED, $slow->getState());
        self::assertSame(Task::COMPLETED, $fast->getState());
        self::assertSame(0, Loop::get()->getStats()['tasks']['active']);
    }

    public function testStartsAllChildrenBeforeTheirDelayedCompletions(): void
    {
        $started = 0;
        $completed = 0;
        $tasks = [];
        for ($i = 0; $i < 8; $i++) {
            $tasks[] = async(static function () use (&$started, &$completed): int {
                $started++;
                delay(0.002);
                $completed++;

                return 1;
            });
        }

        self::assertCount(8, awaitAll(...$tasks));
        self::assertSame(8, $started);
        self::assertSame(8, $completed);
        self::assertSame(0, Loop::get()->getStats()['tasks']['active']);
    }

    public function testCanAwaitGroupFromInsideAnotherTask(): void
    {
        $first = async(static function (): int {
            delay(0.001);

            return 10;
        });
        $second = async(static function (): int {
            delay(0.002);

            return 20;
        });
        $parent = async(static fn(): array => awaitAll($first, $second));

        self::assertSame([10, 20], $parent->await());
    }

    public function testCompletedAggregateDoesNotRetainChildTasks(): void
    {
        $task = async(static fn(): string => 'released');
        $reference = \WeakReference::create($task);

        self::assertSame(['released'], awaitAll($task));
        unset($task);
        gc_collect_cycles();

        self::assertNull($reference->get());
    }

    public function testFailedTaskCanBeCollectedAfterItsExceptionIsReleased(): void
    {
        $task = async(static function (): never {
            throw new RuntimeException('release failure');
        });
        $reference = \WeakReference::create($task);

        try {
            $task->await();
            self::fail('Expected the unobserved-failure diagnostic on the first top-level drive.');
        } catch (\LogicException $diagnostic) {
            self::assertSame('release failure', $diagnostic->getPrevious()?->getMessage());
        }
        try {
            $task->await();
            self::fail('Expected the original Task failure.');
        } catch (RuntimeException $error) {
            self::assertSame('release failure', $error->getMessage());
        }

        unset($task, $diagnostic, $error);
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    public function testCancelledTaskCanBeCollectedAfterItsExceptionIsReleased(): void
    {
        $loop = Loop::get();
        $task = async(static fn() => delay(60.0));
        $reference = \WeakReference::create($task);
        $loop->defer(static fn() => $task->cancel());

        try {
            $task->await();
            self::fail('Expected Task cancellation.');
        } catch (\Omegaalfa\Loop\TaskCancelled $error) {
            self::assertSame(Task::CANCELLED, $task->getState());
        }

        foreach (['tasks', 'fiberTasks', 'fiberWaits'] as $propertyName) {
            $property = new ReflectionProperty(Loop::class, $propertyName);
            self::assertCount(0, $property->getValue($loop), $propertyName . ' retained a canceled Task.');
        }

        unset($task, $error);
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    public function testNestedGroupsCompleteAndPreserveTheirResults(): void
    {
        $first = async(static fn(): string => 'a');
        $second = async(static fn(): string => 'b');
        $third = async(static fn(): string => 'c');
        $parent = async(static function () use ($first, $second, $third): array {
            $inner = awaitAll($first, $second);

            return [$inner, awaitAll($third)];
        });

        self::assertSame([['a', 'b'], ['c']], $parent->await());
        self::assertSame(0, Loop::get()->getStats()['tasks']['active']);
    }

    public function testPropagatesOriginalFailure(): void
    {
        $failure = new RuntimeException('child failed');
        $failed = async(static function () use ($failure): never {
            delay(0.001);
            throw $failure;
        });
        $succeeded = async(static fn(): string => 'ok');

        try {
            awaitAll($failed, $succeeded);
            self::fail('Expected the child exception to propagate.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
    }

    public function testObservesEveryChildFailureAndPropagatesFirstInArgumentOrder(): void
    {
        $firstFailure = new RuntimeException('first argument failure');
        $earlierFailure = new RuntimeException('earlier completion failure');
        $first = async(static function () use ($firstFailure): never {
            delay(0.003);
            throw $firstFailure;
        });
        $second = async(static function () use ($earlierFailure): never {
            delay(0.001);
            throw $earlierFailure;
        });
        $survivorCompleted = false;
        $survivor = async(static function () use (&$survivorCompleted): string {
            delay(0.005);
            $survivorCompleted = true;

            return 'finished';
        });
        $references = [
            \WeakReference::create($first),
            \WeakReference::create($second),
            \WeakReference::create($survivor),
        ];

        try {
            awaitAll($first, $second, $survivor);
            self::fail('Expected the first argument failure to propagate.');
        } catch (RuntimeException $error) {
            self::assertSame($firstFailure, $error);
        }

        self::assertTrue($survivorCompleted);
        self::assertSame(Task::FAILED, $first->getState());
        self::assertSame(Task::FAILED, $second->getState());
        self::assertSame(Task::COMPLETED, $survivor->getState());
        Loop::get()->run(); // No child error remains unobserved or pending.
        unset($first, $second, $survivor, $firstFailure, $earlierFailure, $error);
        gc_collect_cycles();
        foreach ($references as $reference) {
            self::assertNull($reference->get());
        }
    }

    public function testCancellingTaskWaitingForGroupDoesNotCancelItsChildren(): void
    {
        $loop = Loop::get();
        $completedChildren = 0;
        $children = [];
        for ($i = 0; $i < 3; $i++) {
            $children[] = async(static function () use (&$completedChildren): void {
                delay(0.003);
                $completedChildren++;
            });
        }
        $parent = async(static fn(): array => awaitAll(...$children));
        $loop->defer(static fn() => $parent->cancel());

        try {
            $parent->await();
            self::fail('Expected the waiting Task to be cancelled.');
        } catch (\Omegaalfa\Loop\TaskCancelled $cancellation) {
        }

        self::assertSame(Task::CANCELLED, $parent->getState());
        self::assertSame(0, $completedChildren);

        $loop->run();

        self::assertSame(3, $completedChildren);
        foreach ($children as $child) {
            self::assertSame(Task::COMPLETED, $child->getState());
        }
        self::assertSame(0, $loop->getStats()['tasks']['active']);
    }

    public function testThousandsOfAbandonedGroupsReleaseTasksAfterChildrenFinish(): void
    {
        $loop = Loop::get();
        $parents = [];
        $children = [];
        $weakChildren = [];
        $completed = 0;

        for ($i = 0; $i < 1_000; $i++) {
            $child = async(static function () use (&$completed): int {
                delay(0.001);
                $completed++;

                return 1;
            });
            $children[] = $child;
            if ($i % 100 === 0) {
                $weakChildren[] = \WeakReference::create($child);
            }

            $parents[] = async(static fn(): array => awaitAll($child));
            $parent = $parents[array_key_last($parents)];
            $loop->defer(static fn() => $parent->cancel());
        }

        try {
            $parents[0]->await();
            self::fail('Expected the first parent Task to be cancelled.');
        } catch (\Omegaalfa\Loop\TaskCancelled) {
        }

        $loop->run();

        self::assertSame(1_000, $completed);
        self::assertSame(0, $loop->getStats()['tasks']['active']);
        foreach ($parents as $parent) {
            self::assertSame(Task::CANCELLED, $parent->getState());
        }
        unset($parents, $children, $child, $parent);
        gc_collect_cycles();
        foreach ($weakChildren as $reference) {
            self::assertNull($reference->get());
        }
    }

    public function testShutdownCancelsGroupAndChildrenWithoutLeavingWaiters(): void
    {
        $loop = Loop::get();
        $child = async(static function (): never {
            delay(60.0);
        });
        $parent = async(static fn(): array => awaitAll($child));
        $childReference = \WeakReference::create($child);
        $parentReference = \WeakReference::create($parent);
        $loop->defer(static fn() => $loop->shutdown());

        try {
            $parent->await();
            self::fail('Expected shutdown cancellation to reach the waiting parent.');
        } catch (\Omegaalfa\Loop\TaskCancelled $shutdownCancellation) {
        }

        self::assertSame(Task::CANCELLED, $parent->getState());
        self::assertSame(Task::CANCELLED, $child->getState());
        self::assertSame(0, $loop->getStats()['tasks']['active']);
        self::assertSame(0, $loop->getStats()['timers']['active']);
        unset($child, $parent, $shutdownCancellation);
        gc_collect_cycles();
        self::assertNull($childReference->get());
        self::assertNull($parentReference->get());
    }
}
