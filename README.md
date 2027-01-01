# Async Loop

[English](README.md) | [Português (Brasil)](README.pt-BR.md)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/assets/banner-dark.svg">
  <source media="(prefers-color-scheme: light)" srcset="docs/assets/banner-light.svg">
  <img src="docs/assets/banner-light.svg" alt="Async Loop — cooperative concurrency for PHP" width="1280" height="360">
</picture>

[![CI](https://github.com/omegaalfa/async-loop/actions/workflows/ci.yaml/badge.svg?branch=main)](https://github.com/omegaalfa/async-loop/actions/workflows/ci.yaml)
[![Packagist](https://img.shields.io/packagist/v/omegaalfa/async-loop?style=flat&color=087969)](https://packagist.org/packages/omegaalfa/async-loop)
[![PHP](https://img.shields.io/packagist/dependency-v/omegaalfa/async-loop/php?style=flat&color=087969)](https://packagist.org/packages/omegaalfa/async-loop)
[![Declared license](https://img.shields.io/packagist/l/omegaalfa/async-loop?style=flat&color=087969)](#license)

A cooperative event loop for PHP. It runs multiple tasks in the same
process using Fibers and suspends each task while it waits for a timer,
another task, or stream readiness.

The goal is to let operations that spend part of their time waiting
share the process without creating one thread per operation. The Loop does not run
PHP in parallel: while one task runs ordinary PHP code, the others wait
until it finishes or reaches a suspension point.

> **Important:** the library does not turn a blocking function into an
> asynchronous one. `sleep()`, synchronous queries, `file_get_contents()`, or any
> function that blocks the process also stops the event loop while it runs.

## Features

- Fiber-based Tasks with results, exceptions, and cooperative cancellation.
- Monotonic timers and read/write waits with optional timeouts.
- `Semaphore` to limit active operations and `BoundedChannel` for backpressure.
- Automatic selection of `Io\Poll` when available, falling back to `stream_select()`.
- Scalar metrics in `getStats()` and optional detailed I/O measurements.

## Contents

- [Installation](#installation)
- [First run](#first-run)
- [Understanding tasks and Fibers](#understanding-tasks-and-fibers)
- [Creating tasks and collecting results](#creating-tasks-and-collecting-results)
- [Suspending and resuming tasks](#suspending-and-resuming-tasks)
- [Timers](#timers)
- [Waiting for I/O](#waiting-for-io)
- [I/O timeouts](#io-timeouts)
- [Limiting concurrency with Semaphore](#limiting-concurrency-with-semaphore)
- [Backpressure with BoundedChannel](#backpressure-with-boundedchannel)
- [Errors and unawaited failures](#errors-and-unawaited-failures)
- [Cancelling a task](#cancelling-a-task)
- [Stopping and shutting down the Loop](#stopping-and-shutting-down-the-loop)
- [States](#states)
- [Callbacks and fairness](#callbacks-and-fairness)
- [Observability](docs/OBSERVABILITY.md)
- [Streams, drivers, and portability](#streams-drivers-and-portability)
- [What the Loop does not do](#what-the-loop-does-not-do)
- [Common problems](#common-problems)
- [API reference](#api-reference)
- [Tests and benchmarks](#tests-and-benchmarks)
- [Further documentation](#further-documentation)
- [Changelog](CHANGELOG.md)
- [License](#license)

## Installation

The package requires PHP 8.1 or later and no additional runtime extensions.
When the native `Io\Poll` API is available in PHP 8.6, the Loop automatically
selects that backend. On earlier versions or builds without this API,
it falls back to `StreamSelectDriver`.

```sh
composer require omegaalfa/async-loop
```

Package page: [Packagist](https://packagist.org/packages/omegaalfa/async-loop).
After publication, the command above installs the latest stable version.

In a repository checkout:

```sh
composer install
```

All examples below begin with the Composer autoloader:

```php
<?php

require __DIR__ . '/vendor/autoload.php';
```

The helper functions are in the `Omegaalfa\Loop` namespace. The main public
classes are `Loop`, `Task`, `Semaphore`, and `BoundedChannel`, also in that
namespace.

### Production readiness

The package has no mandatory dependencies beyond PHP `^8.1`. The
`Io\Poll` backend is used automatically when available in PHP 8.6; on PHP
8.1–8.5, `StreamSelectDriver` is the fallback. PHPUnit, PHPStan, and Infection
are development dependencies only and are not installed
for production consumers.

## First run

Save this as `example.php` next to `vendor/` and run `php example.php`.
The two tasks share the process while waiting for their timers:

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\awaitAll;
use function Omegaalfa\Loop\delay;
$first = async(static function (): string {
    delay(0.05);
    return 'first';
});
$second = async(static function (): string {
    delay(0.02);
    return 'second';
});
echo implode(', ', awaitAll($first, $second)), PHP_EOL;
```

Output: `first, second`. Results follow the argument order, even
if the second task finishes before the first.

`run()` creates a main task and waits for its result. When that task
waits for other tasks, their Fibers are suspended and the Loop can run
the remaining tasks.

## Understanding tasks and Fibers

A **Task** represents a unit of work. Creating a Task places it
in the Loop queue. It does not start running inside the constructor. The
Loop starts the task in a later cycle.

A **Fiber** is the PHP feature that lets you suspend a call stack and
resume it later in the same process. You normally do not need to create or
resume Fibers directly: the `Task` class and helper functions do that.

A task can, for example:

1. run PHP code;
2. call `delay()`, `pause()`, `await()`, or an I/O wait;
3. suspend its Fiber;
4. let the Loop run another task;
5. continue from the next line when the wait ends.

```mermaid
flowchart LR
    A[Queued Task] --> B[Running Fiber]
    B --> C{Cooperative wait}
    C --> D[Timer]
    C --> E[I/O readiness]
    C --> F[Another Task or synchronization]
    D --> G[Resumption queue]
    E --> G
    F --> G
    G --> B
    B --> H[Result or exception]
```

This model is cooperative. If a task enters an infinite loop or performs
a lengthy synchronous operation without suspending, the Loop cannot interrupt it.

## Creating tasks and collecting results

### `async()`

`async(callable $fn): Task` creates and schedules a task:

```php
use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\delay;

$task = async(static function (): int {
    delay(0.01);
    return 42;
});
```

The callback's return value becomes the task result.

You can also instantiate the class:

```php
use Omegaalfa\Loop\Task;

$task = new Task(static fn(): string => 'pronto');
```

### `await()`

`await(Task $task): mixed` waits for the task to finish and returns its result.
If the task failed, `await()` throws the original exception:

```php
use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\await;

$task = async(static fn(): string => 'resultado');
$value = await($task);
```

In main code, outside a Fiber, `await()` drives the Loop until the awaited
task finishes. Inside a Task, it suspends only the current Fiber.

Use `await()` inside a task when you need another task's result:

```php
$child = async(static function (): string {
    delay(0.02);
    return 'child task response';
});

$parent = async(static function () use ($child): string {
    $childResult = $child->await();
    return 'recebi: ' . $childResult;
});

$value = await($parent);
```

Do not call `await()` inside an ordinary Loop callback: callbacks do not run
in a Task/Fiber, and starting a nested `run()` is not supported.

### `awaitAll()`

`awaitAll(Task ...$tasks): array` waits for the group inside an aggregator Task,
keeping a single Loop execution in the top-level context. It returns results
in the same order and with the same keys as the arguments:

```php
$tasks = [];
foreach ([10, 20, 30] as $number) {
    $tasks[] = async(static function () use ($number): int {
        delay(0.01);
        return $number * 2;
    });
}

$values = awaitAll(...$tasks); // [20, 40, 60]
```

If a task fails, `awaitAll()` continues waiting for and observing the others;
it then propagates the first exception in argument order. Sibling tasks are not
cancelled automatically. Cancelling the Task calling `awaitAll()` cancels
its wait, but the group continues observing the child Tasks, which are also not
cancelled. This prevents later failures from going unobserved. The group uses
one additional aggregator Task/Fiber. If the program needs to handle every failure
individually, use `try/catch` inside each task.

### Inspecting a Task

```php
$task->getId();      // numeric identifier
$task->getState();   // current state
$task->isDone();     // true in completed, failed, or cancelled states
$task->getError();   // Throwable or null
```

These methods are for diagnostics. To receive the result or exception,
prefer `await()`.

## Suspending and resuming tasks

The waits below can only be called inside a Task because they require
a current Fiber.

### `delay()` and `sleep()`

`delay(float $seconds): void` and `Loop::sleep(float $seconds): void` suspend the
current task until the timer expires. The process does not sleep: the Loop can
run another task during that interval.

```php
use function Omegaalfa\Loop\delay;
use function Omegaalfa\Loop\async;

$task = async(static function (): void {
    echo "antes\n";
    delay(0.25);
    echo "depois de aproximadamente 250 ms\n";
});
```

Deadlines are measured with a monotonic clock (`hrtime()`), which does not depend on
adjustments to the system wall clock. The timer determines when the task can
continue; process and system load may delay resumption.

### `pause()`

`pause(): void` suspends the task and puts it back into the Loop's cooperative
execution flow without waiting for a time interval:

```php
use function Omegaalfa\Loop\pause;
use function Omegaalfa\Loop\async;

$items = range(1, 100);

$task = async(static function () use ($items): void {
    foreach ($items as $item) {
        echo "processing {$item}\n";
        pause(); // lets other tasks make progress
    }
});
```

`pause()` does not make processing parallel. It only yields execution.

## Timers

`Loop::after(float $seconds, Closure $callback): void` schedules a callback for
future execution:

```php
use Omegaalfa\Loop\Loop;

$loop = Loop::get();
$loop->after(1.0, static function (): void {
    echo "one second elapsed\n";
});
$loop->run();
```

The callback is executed by the Loop, but not inside a Task. It therefore cannot
call `delay()`, `pause()`, or `await()` directly. If you need an operation
that can suspend, create a Task:

```php
use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\delay;

$loop->after(1.0, static function (): void {
    async(static function (): void {
        delay(0.1);
        echo "work completed\n";
    });
});
$loop->run();
```

The `after()` callback timer currently has no public identifier for
individual cancellation. Timers used by `sleep()` are associated with the Task and
removed when it is cancelled. `shutdown()` clears all pending
Loop timers.

## Waiting for I/O

The default driver uses PHP 8.6's native polling API when it is
available. On other builds, the Loop automatically selects
`StreamSelectDriver`. The `waitReadable()` and `waitWritable()` operations suspend
the Task until the stream signals readiness:

```php
use Omegaalfa\Loop\Loop;

$task = async(static function () use ($socket): string {
    Loop::get()->waitReadable($socket);
    return (string) fread($socket, 4096);
});
```

Complete example with a local socket pair:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Omegaalfa\Loop\Loop;
use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\awaitAll;

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
        throw new RuntimeException('Unable to create the socket pair.');
}
[$reader, $writer] = $pair;
stream_set_blocking($reader, false);
stream_set_blocking($writer, false);

$readTask = async(static function () use ($reader): string {
    Loop::get()->waitReadable($reader);
    $data = fread($reader, 1024);
    if ($data === false) {
        throw new RuntimeException('Falha na leitura.');
    }
    return $data;
});

$writeTask = async(static function () use ($writer): int {
    Loop::get()->waitWritable($writer);
    $written = fwrite($writer, 'message');
    if ($written === false) {
        throw new RuntimeException('Falha na escrita.');
    }
    return $written;
});

[$message, $written] = awaitAll($readTask, $writeTask);
fclose($reader);
fclose($writer);
```

This example uses `stream_socket_pair()` and requires PHP support for
sockets and local pairs on the operating system. The library itself does not require
the `sockets` extension for Tasks and timers.

In real use, readiness does not mean an arbitrarily large read
will complete in one call. Use nonblocking streams, check the return
value of `fread()`/`fwrite()`, and repeat the operation when necessary.
Only one Task can wait to read from the same stream at a time; the same applies
to write waits. The library does not close streams supplied by
the application.

Equivalent functions are available: `readable($stream)` and
`writable($stream)`. They do not accept a timeout.

## I/O timeouts

The Loop calls accept an optional timeout in seconds:

```php
use Omegaalfa\Loop\IoTimeoutException;
use Omegaalfa\Loop\Loop;

$task = async(static function () use ($socket): ?string {
    try {
        Loop::get()->waitReadable($socket, 0.5);
    } catch (IoTimeoutException) {
        return null; // no data arrived within half a second
    }
    return (string) fread($socket, 4096);
});
```

- Omitting the argument or passing `null` leaves the wait without a deadline.
- `0` is valid and means the timeout expires immediately if the wait has not
  completed before the timer is processed.
- Negative values, `INF`, `-INF`, `NAN`, and deadlines outside the supported
  monotonic range throw `InvalidArgumentException`.
- When the timeout expires, `IoTimeoutException` is thrown at the wait point.
  Catch it in the task if this is an expected condition; otherwise, the Task
  ends as `failed`.

Readiness, timeout, and cancellation compete for the same wait. Only the first
completion processed is delivered. The completed wait removes its corresponding
timer or I/O registration; late events do not resume the Fiber again.

## Limiting concurrency with Semaphore

`Semaphore` limits active operations. When no permit is available, the Task suspends in
a FIFO queue without blocking the process:

`fetchAsync()` below represents a function in your application:
it must wait cooperatively for the network result before returning.

```php
use Omegaalfa\Loop\Semaphore;
use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\awaitAll;
use function Omegaalfa\Loop\delay;

$connections = new Semaphore(20); // up to 20 operations inside the callback
$urls = ['https://example.test/a', 'https://example.test/b'];
$tasks = [];

foreach ($urls as $url) {
    $tasks[] = async(static function () use ($connections, $url): string {
        return $connections->withPermit(static function () use ($url): string {
            delay(0.01); // replace with a cooperative client operation
            return $url;
        });
    });
}

$responses = awaitAll(...$tasks);
```

The callback passed to `withPermit()` must cover the entire lifetime of the
limited operation. If it starts work that continues after it returns, the permit
will be released too early to limit that work.

The permit is released automatically in `finally` after a return, exception, or
cooperative cancellation. `close()` prevents new acquisitions and causes waiting
tasks to receive `SemaphoreClosedException`. Operations that already hold
a permit can finish or clean up their resources. `close()` is idempotent.

```php
$semaphore->close();
```

The semaphore does not limit how many Tasks have already been created or the size of
the Task queue or the semaphore's own waiter queue. To limit memory, also control
work admission in the application, for example by creating new Tasks
only when a previous result has been consumed.

Simple metrics are available through `getActiveCount()`, `getWaitingCount()`,
and `isClosed()`.

## Backpressure with BoundedChannel

`Semaphore` limits how many operations enter a critical section. It does not
limit how many Tasks the application has already created. To decouple value
producers from a fixed set of consumers, use `BoundedChannel`:

```php
use Omegaalfa\Loop\BoundedChannel;
use Omegaalfa\Loop\ChannelClosedException;
use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\awaitAll;

$items = range(1, 20);

$channel = new BoundedChannel(100);

$producer = async(static function () use ($channel, $items): void {
    foreach ($items as $item) {
        $channel->send($item); // suspends if all 100 slots are occupied
    }
    $channel->close();
});

$workers = [];
for ($worker = 0; $worker < 8; $worker++) {
    $workers[] = async(static function () use ($channel): void {
        try {
            while (true) {
                $item = $channel->receive();
                echo "processed {$item}\n";
            }
        } catch (ChannelClosedException) {
            // The producer closed the channel and all values have been processed.
        }
    });
}

awaitAll($producer, ...$workers);
```

This pattern creates a fixed number of consumer Tasks instead of creating a Task
for each item. The message queue never exceeds its capacity. If it fills up,
producers suspend until a consumer frees space. This controls the message
queue, but the application must still limit how many producers it creates.

Messages accepted before `close()` are preserved and can be drained.
Sends still waiting for capacity fail with `ChannelClosedException`;
receives fail with the same exception only after the closed channel
becomes empty. Cancelling a consumer after a message has been reserved returns
that message to the front of the queue. The full contract is in
[BOUNDED_CHANNEL.md](docs/BOUNDED_CHANNEL.md).

## Errors and unawaited failures

An exception not caught by a Task callback is stored in that Task and its
state becomes `failed`. Calling `await()` throws the original exception:

```php
$task = async(static function (): never {
    throw new DomainException('Unable to process the item.');
});

try {
    await($task);
} catch (DomainException $error) {
    echo $error->getMessage();
}
```

A Task that fails and is never awaited is not silently ignored. When the
Loop reaches a point where there is no work to execute, it throws a
diagnostic `LogicException` with the original failure as its previous exception.
Keep references to important Tasks and await their results.

`IoDriver` errors, such as `StreamClosedException` or `StreamSelectException`,
are delivered to the Task that was waiting on the stream. It can catch the
exception around `waitReadable()`/`waitWritable()`.

## Cancelling a task

`Task::cancel(): bool` requests cooperative cancellation:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Omegaalfa\Loop\TaskCancelled;
use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\await;
use function Omegaalfa\Loop\delay;

$task = async(static function (): void {
    try {
        while (true) {
            // Replace with the next short step of your work.
            echo "processing...\n";
            delay(1.0);
        }
    } finally {
        // Release resources opened by this task here.
        echo "cleanup executed\n";
    }
});

$canceller = async(static function () use ($task): void {
    delay(0.01);
    $task->cancel();
});

try {
    await($task);
} catch (TaskCancelled) {
    echo "task cancelled\n";
}
await($canceller);
```

The method returns `true` when it accepts a request and `false` if the task has
already finished or cancellation was already requested. If the task is suspended
in a Loop wait, the registration is removed and `TaskCancelled` is delivered to the
Fiber. This allows `finally` blocks to run. If it is running synchronous PHP,
cancellation is only observed at the next cooperative point; the Loop
does not interrupt a blocking function.

A task can catch `TaskCancelled`; if it does, it can continue and even
finish as `completed`. If the exception leaves the callback, the final state is
`cancelled`. `await()` on a cancelled task throws `TaskCancelled`.

Cancelling a task does not automatically cancel other tasks it is
awaiting. Stale timer, I/O, semaphore, or other Task waits are
invalidated to prevent duplicate resumptions.

## Stopping and shutting down the Loop

The Loop is a per-process singleton, accessed through `Loop::get()`.

### `stop()` is temporary

`stop()` makes the current `run()` call return. The Loop remains active and can
run again. Pending tasks, timers, and callbacks are preserved:

```php
use Omegaalfa\Loop\Loop;

$loop = Loop::get();
$loop->defer(static fn() => $loop->stop());
$loop->defer(static fn() => print "continua pendente\n");

$loop->run(); // stops after the callback that requested stop
$loop->run(); // continues pending work
```

### `shutdown()` is permanent

`shutdown()` starts terminal shutdown: it discards pending callbacks and timers,
removes I/O watchers, and requests cooperative cancellation of
active Tasks. Tasks can execute `finally` and suspend for asynchronous
cleanup. Once all of them finish, the Loop becomes `shut_down` and cannot
run again.

```php
$loop = Loop::get();
$loop->shutdown();
```

Repeated `shutdown()` calls have no additional effect. Subsequent calls
to `run()`, Task creation, `defer()`, or public scheduling with `after()` are
rejected. The Loop does not close external streams.

If `shutdown()` is called from inside a Task, callback, or timer, it starts
shutdown and the current execution returns normally to the Loop, which drives
cleanup. There is no forced termination or maximum deadline: blocking synchronous code,
a Task that catches cancellation, or cleanup that never finishes can delay
or prevent shutdown.

You can query the state with `Loop::getState()`: `active`, `shutting_down`,
or `shut_down`.

There is no mandatory `pcntl` dependency. Operating system signal integration
is not part of the core; use programmatic lifecycle control.

## States

### Task states

| State | Meaning |
|---|---|
| `queued` | created and waiting to start |
| `running` | executing in its Fiber |
| `suspended` | waiting for a timer, I/O, another Task, a semaphore, or `pause()` |
| `completed` | callback returned normally |
| `failed` | callback ended with an uncaught exception |
| `cancelled` | `TaskCancelled` left the callback |

The last three states are terminal. A task that catches `TaskCancelled`
can finish normally and become `completed`.

### Loop states

```text
active --shutdown()--> shutting_down --cleanup complete--> shut_down
  |
  +--stop()--> active (run returns; a future run() call can continue)
```

## Callbacks and fairness

Ordinary callbacks can be added with `Loop::defer(Closure $callback)`.
They execute in FIFO order and do not automatically run inside Fibers. Use
Tasks for work that needs to suspend.

```php
use Omegaalfa\Loop\Loop;

$loop = Loop::get();
$loop->defer(static fn() => print "executado pelo Loop\n");
$loop->run();
```

To prevent a permanently busy queue from blocking timer
or I/O progress, the scheduler applies per-cycle budgets: at most 256 callbacks,
256 timers, and 256 I/O events in each corresponding stage. These budgets
are part of the internal fairness policy and cannot be configured through the public API.
They do not limit the total amount the application can enqueue.

Fairness is also not backpressure. To limit active operations, use
`Semaphore`; to limit memory, control how many Tasks your application creates.

## Streams, drivers, and portability

When available in PHP 8.6, the default driver is `PollDriver`, based on the `Io\Poll` API, which maintains
persistent native watchers and selects the appropriate platform backend
(for example, `epoll` on Linux). On earlier versions or builds without the API, the Loop uses
`StreamSelectDriver`. Streams must be valid resources and should normally
be configured as nonblocking.
Streams closed during a wait produce `StreamClosedException`. Actual
polling failures produce `StreamSelectException` for compatibility; recognized
interruptions make the Loop recalculate the next deadline.

The Loop removes its registrations but does not close application-owned streams.
The code that opened the stream is responsible for closing it in a `finally` block or after use.

The `StreamSelectDriver` fallback has limits that depend on the PHP version/build and operating
system. On POSIX, descriptors may be subject to `FD_SETSIZE`; on
Windows, `proc_open()` pipes and `STDIN` behave differently. Not every stream
wrapper is selectable. For workloads with many descriptors, use PHP 8.6
so `PollDriver` can avoid these limits. The high-concurrency test is
in [`examples/high_concurrency_c10k.php`](examples/high_concurrency_c10k.php):

```sh
php examples/high_concurrency_c10k.php
```

The `IoDriver` contract isolates multiplexing. A driver can be supplied when
the singleton is first initialized:

```php
use Omegaalfa\Loop\IoDriver;
use Omegaalfa\Loop\Loop;

// $driver must implement the IoDriver contract.
$loop = Loop::get($driver);
```

Once the singleton has been created, its driver cannot be replaced. Tasks and
their contracts do not depend on the selected driver.

## What the Loop does not do

- It does not run PHP code in parallel or on multiple CPUs.
- It does not interrupt blocking synchronous code.
- It does not automatically make streams or file functions nonblocking.
- It does not provide a high-level TCP server, HTTP client, repeating timers, or
  file watchers in this API.
- It does not impose a global limit on callback queues, Tasks, or pending operations.
- It does not close external resources during cancellation or shutdown.
- It does not install signal handlers or depend on `pcntl`.

## Common problems

### “The task was created, but nothing happened”

Creating a Task only schedules it. The program needs to run the Loop: await the
Task with `await()`/`awaitAll()`, use the `run()` function, or call
`Loop::get()->run()` directly.

### “I got `Fiber::suspend()` outside a Fiber”

`delay()`, `pause()`, `await()` on another Task, and stream waits must
execute inside a Task. A `defer()`/`after()` callback is not
a Task. Create a Task from it if you need to suspend:

```php
$loop->defer(static function (): void {
    async(static function (): void {
        delay(0.1);
        fazerUmaEtapa();
    });
});
```

### “The Loop stopped after `stop()`”

This is expected: `stop()` interrupts only the current `run()` call. Call
`run()` again to process pending work. For terminal
shutdown, use `shutdown()`.

### “My timeout expired later than the configured value”

The timer marks the earliest instant at which the Task can resume. The Loop and
operating system still need to process that resumption. High load or
lengthy synchronous code can delay it; a timeout does not guarantee real-time
execution.

### “The stream is ready, but my read did not receive all the bytes”

Readiness means an operation can make progress, not that the entire message
has arrived. Use nonblocking streams, maintain a buffer, and keep waiting
when bytes are still missing. For network protocols, handle EOF and errors too.

### “The application failed with a LogicException at the end of the Loop”

A Task probably failed without anyone calling `await()` on it. Keep
references to important Tasks and await their results, catching expected
exceptions. The diagnostic `LogicException` preserves the original
failure through `getPrevious()`.

### “Shutdown never finishes”

Shutdown is cooperative. A Task can catch `TaskCancelled`, block
in synchronous code, or wait indefinitely during `finally`.
Review cleanup routines; there is no forced interruption or maximum deadline.

## API reference

### Helper functions (`Omegaalfa\Loop`)

| Function | Description |
|---|---|
| `async(callable $fn): Task` | creates and schedules a Task |
| `await(Task $task): mixed` | waits for a Task and returns its result |
| `awaitAll(Task ...$tasks): array` | waits for multiple Tasks in the supplied order |
| `run(callable $main): mixed` | creates the main Task and returns its result |
| `delay(float $seconds): void` | waits for a timer inside a Task |
| `pause(): void` | yields execution of the current Task |
| `readable($stream): void` | waits for readability without a timeout inside a Task |
| `writable($stream): void` | waits for writability without a timeout inside a Task |

### `Loop`

| Method | Description |
|---|---|
| `Loop::get(?IoDriver $driver = null): Loop` | gets the singleton; driver accepted only on the first call |
| `defer(Closure $callback): void` | schedules a FIFO callback |
| `after(float $seconds, Closure $callback): void` | schedules a one-time callback |
| `pause(): void` | suspends the current Task until it is scheduled again |
| `sleep(float $seconds): void` | suspends the current Task on a timer |
| `waitReadable($stream, float\|int\|null $timeout = null): void` | waits for read readiness |
| `waitWritable($stream, float\|int\|null $timeout = null): void` | waits for write readiness |
| `run(?Closure $stop = null): void` | runs until stopped, finished, or the condition returns `true` |
| `stop(): void` | interrupts the current execution, preserving the Loop |
| `shutdown(): void` | starts cooperative terminal shutdown |
| `getState(): string` | returns the Loop state |
| `getStats(): array` | scalar snapshot of tasks, queues, timers, I/O, and totals |
| `enableDetailedTelemetry(bool $enabled = true): Loop` | includes accumulated I/O wait time in `poll_time_ns` |

In addition to the existing metrics, the `getStats()` snapshot includes `ticks`,
`io_waits`, `io_events`, and `context_switches`.
These counters are scalars and do not create objects during the Loop cycle. To measure
the accumulated time inside the I/O driver, explicitly enable telemetry:

```php
$loop = Loop::get()->enableDetailedTelemetry();
$loop->run();

$pollTimeNs = $loop->getStats()['poll_time_ns'];
```

`poll_time_ns` appears only when detailed telemetry is enabled.

### `Task`

| Method | Description |
|---|---|
| `new Task(callable $fn)` | creates and schedules a Task |
| `await(): mixed` | gets the result or throws the exception/cancellation |
| `cancel(): bool` | requests cooperative cancellation |
| `getId(): int` | returns the identifier |
| `getState(): string` | returns the state |
| `isDone(): bool` | reports whether it is in a terminal state |
| `getError(): ?Throwable` | retrieves the terminal exception, if any |

### `Semaphore`

| Method/property | Description |
|---|---|
| `new Semaphore(int $capacity)` | creates a limiter with positive capacity |
| `withPermit(callable $operation): mixed` | executes an operation while holding a permit |
| `close(): void` | closes and fails waiters |
| `getActiveCount(): int` | retrieves the number of operations holding permits |
| `getWaitingCount(): int` | retrieves the number of waiters |
| `getStats(): array` | snapshot of capacity, activity, and waiters |
| `isClosed(): bool` | reports whether it has been closed |
| `capacity: int` | configured capacity, read-only |

### `BoundedChannel`

| Method/property | Description |
|---|---|
| `new BoundedChannel(int $capacity)` | creates a FIFO buffer with positive capacity |
| `send(mixed $value): void` | sends, suspending the producer if the buffer is full |
| `receive(): mixed` | receives the oldest message, suspending if empty |
| `close(): void` | rejects future sends and allows accepted messages to drain |
| `getQueueDepth(): int` | retrieves the number of messages currently buffered |
| `getPeakQueueDepth(): int` | retrieves the highest observed buffer depth |
| `getWaitingSenders(): int` | retrieves the number of blocked producers |
| `getWaitingReceivers(): int` | retrieves the number of blocked consumers |
| `getStats(): array` | snapshot of capacity, messages, and waiters |
| `isClosed(): bool` | reports whether the channel has been closed |
| `capacity: int` | configured capacity, read-only |

### `IoDriver` and exceptions

`IoDriver` is the public driver contract used by `Loop::get()`. Custom drivers
must implement `registerRead()`, `registerWrite()`, `removeRead()`,
`removeWrite()`, `wait()`, and `clear()`. The Loop owns task resumption and
generation checks; a driver must not resume Fibers or close caller-owned
streams.

The public failure types are `TaskCancelled`, `IoTimeoutException`,
`StreamClosedException`, `StreamSelectException`, `SemaphoreClosedException`,
and `ChannelClosedException`. Catch the narrowest expected exception around
the operation that can throw it.

## Tests and benchmarks

Run the regression suite with:

```sh
composer test
```

To contribute, install dependencies with `composer install` on PHP 8.2 or
later (PHPUnit 11 requires 8.2). The library runtime declares PHP `^8.1`;
CI configures tests on 8.2–8.6 and a production smoke test on 8.1.

| Command | Purpose |
|---|---|
| `composer quality:stan` | PHPStan level 6 on `src/` |
| `composer quality:cs` | Checks style without changing files |
| `composer quality:fix` | Applies the configured formatting |
| `composer quality` | Static analysis and style checks |
| `composer test-coverage` | Coverage with Xdebug |

The scalability test creates 600 TCP connections and checks the default driver above
the common `FD_SETSIZE` limit:

```sh
vendor/bin/phpunit --no-coverage tests/PollDriverScalabilityTest.php
```

The version-controlled benchmark compares `PollDriver` and `StreamSelectDriver` with persistent
local TCP connections. Run it on PHP 8.6 in an environment that allows
loopback listeners:

```sh
php benchmarks/poll_driver.php
```

It measures scenarios with 500, 1,000, and 2,000 keep-alive connections and reports
median latency, p95, p99, and operations per second. Measurements depend on PHP, the operating
system, hardware, and load; do not treat numbers from another machine as
a performance guarantee. See [`benchmarks/README.md`](benchmarks/README.md)
for the scenario limitations.

## Further documentation

- [Cooperative cancellation](docs/CANCELLATION.md)
- [Shutdown](docs/SHUTDOWN.md)
- [I/O timeouts](docs/IO_TIMEOUTS.md)
- [I/O driver contract and limits](docs/IO_DRIVERS.md)
- [Scheduler fairness](docs/SCHEDULING.md)
- [Semaphore and backpressure](docs/SEMAPHORE.md)
- [Bounded channel and real backpressure](docs/BOUNDED_CHANNEL.md)
- [Observability and statistics](docs/OBSERVABILITY.md)
- [Visual identity and assets](docs/BRAND.md)
- [Security policy](SECURITY.md)
- [Contributing](CONTRIBUTING.md)
- [Changelog](CHANGELOG.md)

## License

`composer.json` declares the MIT license. This checkout does not contain a
`LICENSE` file; contact the maintainers for the license text.
