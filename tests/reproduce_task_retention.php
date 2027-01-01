<?php

declare(strict_types=1);

/**
 * Standalone WeakReference reproducer for terminal Task retention.
 * Run with: php -n tests/reproduce_task_retention.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\Task;

use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\awaitAll;
use function Omegaalfa\Loop\delay;

function resetLoop(): void
{
    (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
}

/** @return list<WeakReference<Task>> */
function reproduce(string $case): array
{
    resetLoop();
    $loop = Loop::get();

    if ($case === 'normal') {
        $task = async(static fn (): int => 1);
        $references = [WeakReference::create($task)];
        $task->await();
    } elseif ($case === 'failed') {
        $task = async(static function (): never {
            throw new RuntimeException('task failed');
        });
        $references = [WeakReference::create($task)];
        try {
            $task->await();
        } catch (RuntimeException) {
        }
        try {
            $task->await();
        } catch (RuntimeException $error) {
        }
    } elseif ($case === 'cancel_queued') {
        $task = async(static fn (): int => 1);
        $references = [WeakReference::create($task)];
        $task->cancel();
        try {
            $task->await();
        } catch (Throwable $error) {
        }
        $loop->run();
    } elseif ($case === 'cancel_suspended') {
        $task = async(static fn () => delay(60.0));
        $references = [WeakReference::create($task)];
        $weakTask = $references[0];
        $loop->defer(static fn () => $weakTask->get()?->cancel());
        try {
            $task->await();
        } catch (Throwable $error) {
        }
    } elseif ($case === 'stop') {
        $task = async(static fn (): int => 1);
        $references = [WeakReference::create($task)];
        $loop->defer(static fn () => $loop->stop());
        $loop->run();
    } elseif ($case === 'await') {
        $child = async(static fn (): int => 1);
        $parent = async(static fn (): mixed => $child->await());
        $references = [WeakReference::create($child), WeakReference::create($parent)];
        $parent->await();
    } elseif ($case === 'await_all_success') {
        $child = async(static fn (): int => 1);
        $parent = async(static fn (): array => awaitAll($child));
        $references = [WeakReference::create($child), WeakReference::create($parent)];
        $parent->await();
    } elseif ($case === 'await_all_failures') {
        $first = async(static function (): never {
            throw new RuntimeException('first');
        });
        $second = async(static function (): never {
            throw new RuntimeException('second');
        });
        $references = [WeakReference::create($first), WeakReference::create($second)];
        try {
            awaitAll($first, $second);
        } catch (RuntimeException $error) {
        }
        $loop->run();
    } elseif ($case === 'await_all_parent_cancel') {
        $child = async(static function (): int {
            delay(0.001);
            return 1;
        });
        $parent = async(static fn (): array => awaitAll($child));
        $references = [WeakReference::create($child), WeakReference::create($parent)];
        $weakParent = $references[1];
        $loop->defer(static fn () => $weakParent->get()?->cancel());
        try {
            $parent->await();
        } catch (Throwable $error) {
        }
        $loop->run();
    } elseif ($case === 'shutdown') {
        $child = async(static fn () => delay(60.0));
        $parent = async(static fn (): array => awaitAll($child));
        $references = [WeakReference::create($child), WeakReference::create($parent)];
        $loop->defer(static fn () => $loop->shutdown());
        try {
            $parent->await();
        } catch (Throwable $error) {
        }
    } else {
        throw new InvalidArgumentException('Unknown reproducer case: ' . $case);
    }

    unset($task, $child, $parent, $first, $second, $error, $weakTask, $weakParent, $loop);
    gc_collect_cycles();
    $aliveAtScopeExit = count(array_filter($references, static fn (WeakReference $reference): bool => $reference->get() !== null));
    printf("%-24s retained-in-scope=%d/%d\n", $case, $aliveAtScopeExit, count($references));

    return $references;
}

$cases = [
    'normal',
    'failed',
    'cancel_queued',
    'cancel_suspended',
    'stop',
    'await',
    'await_all_success',
    'await_all_failures',
    'await_all_parent_cancel',
    'shutdown',
];

foreach ($cases as $case) {
    $references = reproduce($case);
    $alive = count(array_filter($references, static fn (WeakReference $reference): bool => $reference->get() !== null));
    printf("%-24s retained=%d/%d\n", $case, $alive, count($references));
}

resetLoop();
$loop = Loop::get();
$references = [];
for ($i = 0; $i < 2_000; $i++) {
    $task = async(static fn (): int => 1);
    if ($i % 100 === 0) {
        $references[] = WeakReference::create($task);
    }
    $task->await();
    unset($task);
}
gc_collect_cycles();
$alive = count(array_filter($references, static fn (WeakReference $reference): bool => $reference->get() !== null));
printf("%-24s retained=%d/%d active=%d\n", 'normal_2000_samples', $alive, count($references), $loop->getStats()['tasks']['active']);

resetLoop();
$loop = Loop::get();
$tasks = [];
$references = [];
for ($i = 0; $i < 2_000; $i++) {
    $task = async(static function (): never {
        throw new RuntimeException('stress failure');
    });
    $tasks[] = $task;
    if ($i % 100 === 0) {
        $references[] = WeakReference::create($task);
    }
}
try {
    awaitAll(...$tasks);
} catch (RuntimeException $error) {
}
unset($tasks, $task, $error);
gc_collect_cycles();
$alive = count(array_filter($references, static fn (WeakReference $reference): bool => $reference->get() !== null));
printf("%-24s retained=%d/%d active=%d\n", 'failed_2000_samples', $alive, count($references), $loop->getStats()['tasks']['active']);
