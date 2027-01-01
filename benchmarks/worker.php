<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$baselineSource = getenv('OMEGAALFA_BENCH_SOURCE_DIR');
if (is_string($baselineSource) && $baselineSource !== '') {
    spl_autoload_register(static function (string $class) use ($baselineSource): void {
        $prefix = 'Omegaalfa\\Loop\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $file = rtrim($baselineSource, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }, true, true);
}

use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\Semaphore;
use Omegaalfa\Loop\Task;
use Omegaalfa\FiberEventLoop\FiberEventLoop as FiberEventLoop;
use React\EventLoop\Loop as ReactLoop;
use React\EventLoop\LoopInterface;
use Revolt\EventLoop;

$scenario = $argv[1] ?? '';
$implementation = $argv[2] ?? '';
$warmup = ($argv[3] ?? '0') === '1';
$count = scenarioCount($scenario);
$errors = 0;
$completed = 0;
$latencies = [];
$maxLagUs = null;
$maxBacklog = 0;
$diagnostics = [];
$startUsage = getrusage();
$started = hrtime(true);
$statsMode = getenv('OMEGAALFA_STATS_MODE') ?: 'never';
if ($implementation === 'omegaalfa' && $statsMode === 'once') {
    observeLoopStats();
}

try {
    if (str_starts_with($scenario, 'callbacks_')) {
        runCallbacks($implementation, $count, $completed);
    } elseif (str_starts_with($scenario, 'fibers_')) {
        runFibers($implementation, $count, $completed);
    } elseif (str_starts_with($scenario, 'timer_cancel_')) {
        runTimerCancellation($implementation, $count, $completed, $latencies);
    } elseif (str_starts_with($scenario, 'timers_')) {
        runTimers($implementation, $count, $completed, $latencies);
    } elseif (str_starts_with($scenario, 'concurrency_') || str_starts_with($scenario, 'fair_concurrency_')) {
        runConcurrency($implementation, $count, $completed, $latencies);
    } elseif ($scenario === 'io_timeout_200') {
        runIoTimeout($implementation, $count, $completed, $latencies);
    } elseif ($scenario === 'io' || str_starts_with($scenario, 'io_')) {
        $ioCount = $scenario === 'io' ? 200 : $count;
        runIo($implementation, $ioCount, $completed, $latencies);
        $count = $ioCount;
    } elseif ($scenario === 'mixed' || $scenario === 'fair_mixed') {
        runMixed($implementation, $completed, $latencies, $maxLagUs);
        $count = 11_150;
    } elseif ($scenario === 'idle') {
        runIdle($implementation, $completed);
        $count = 1;
    } elseif (str_starts_with($scenario, 'backpressure_')) {
        runBackpressure($implementation, $scenario, $completed, $latencies, $maxBacklog);
        $count = 1_000;
    } elseif ($scenario === 'channel_100000') {
        runChannelWorkload($implementation, $count, $completed, $diagnostics);
    } elseif ($scenario === 'stats_callbacks_10000') {
        runStatsCallbacks($implementation, $count, $completed, $diagnostics);
    } elseif (str_starts_with($scenario, 'fair_')) {
        runFairness($implementation, $scenario, $completed, $latencies, $maxLagUs, $maxBacklog);
        $count = $completed;
    } elseif ($scenario === 'producer') {
        runProducer($implementation, $completed, $maxBacklog);
        $count = $completed;
    } else {
        throw new RuntimeException('Unknown scenario: ' . $scenario);
    }
} catch (Throwable $error) {
    $errors++;
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . PHP_EOL);
}

$finished = hrtime(true);
$endUsage = getrusage();
$elapsedMs = ($finished - $started) / 1_000_000;
$cpuMs = usageMs($endUsage) - usageMs($startUsage);
$userCpuMs = usageUserMs($endUsage) - usageUserMs($startUsage);
$systemCpuMs = max(0.0, $cpuMs - $userCpuMs);
$peakMemory = memory_get_peak_usage(true) / 1_048_576;
$valid = $errors === 0 && expectedCompleted($scenario, $completed);
echo json_encode([
    'scenario' => $scenario, 'implementation' => $implementation, 'warmup' => $warmup,
    'valid' => $valid, 'elapsed_ms' => $elapsedMs,
    'throughput_ops_s' => $elapsedMs > 0 ? $completed / ($elapsedMs / 1000) : 0,
    'cpu_ms' => $cpuMs, 'user_cpu_ms' => $userCpuMs, 'system_cpu_ms' => $systemCpuMs,
    'peak_memory_mib' => $peakMemory, 'cost_ns_per_op' => $completed > 0 ? ($finished - $started) / $completed : null,
    'completed' => $completed, 'errors' => $errors, 'latencies_us' => $latencies,
    'p50_us' => percentile($latencies, .50), 'p95_us' => percentile($latencies, .95),
    'p99_us' => percentile($latencies, .99), 'max_lag_us' => $maxLagUs,
    'max_backlog' => $maxBacklog,
    'max_active_operations' => str_starts_with($scenario, 'backpressure_') ? $maxBacklog : null,
    'diagnostics' => $diagnostics,
    'warmup_process' => $warmup,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($valid ? 0 : 3);

function scenarioCount(string $scenario): int
{
    if (str_starts_with($scenario, 'backpressure_')) return 1_000;
    if (preg_match('/_(\d+)$/', $scenario, $m)) { return (int) $m[1]; }
    return match ($scenario) { 'io' => 200, 'mixed', 'fair_mixed' => 11_150, 'idle' => 1, default => 0 };
}

function expectedCompleted(string $scenario, int $completed): bool
{
    if ($scenario === 'producer' || str_starts_with($scenario, 'fair_')) return $completed > 0;
    return $completed === scenarioCount($scenario);
}

function runCallbacks(string $impl, int $n, int &$done): void
{
    $callback = static function () use (&$done, $impl): void { observeLoopStatsIfFrequent($impl); $done++; };
    if ($impl === 'omegaalfa') {
        $loop = Loop::get(); for ($i = 0; $i < $n; $i++) $loop->defer($callback); $loop->run(); return;
    }
    if ($impl === 'reactphp') {
        $loop = ReactLoop::get(); for ($i = 0; $i < $n; $i++) $loop->futureTick($callback); $loop->run(); return;
    }
    if ($impl === 'fiber_event_loop') {
        $loop = fiberEventLoop();
        for ($i = 0; $i < $n; $i++) $loop->defer($callback);
        $loop->run();
        return;
    }
    for ($i = 0; $i < $n; $i++) EventLoop::defer($callback);
    EventLoop::run();
}

function runStatsCallbacks(string $impl, int $n, int &$done, array &$diagnostics): void
{
    if ($impl !== 'omegaalfa') {
        throw new RuntimeException('Loop stats are only available in Omegaalfa.');
    }

    $loop = Loop::get();
    for ($i = 0; $i < $n; $i++) {
        $loop->defer(static function () use (&$done, &$diagnostics, $loop): void {
            observeLoopStats();
            $done++;
        });
    }
    $loop->run();
}

function runChannelWorkload(string $impl, int $n, int &$done, array &$diagnostics): void
{
    if ($impl !== 'omegaalfa') {
        throw new RuntimeException('BoundedChannel is only available in Omegaalfa.');
    }

    $channel = new \Omegaalfa\Loop\BoundedChannel(1);
    $consumerCount = 4;
    $perConsumer = intdiv($n, $consumerCount);
    $sum = 0;
    $consumers = [];
    for ($i = 0; $i < $consumerCount; $i++) {
        $consumers[] = new Task(static function () use ($channel, $perConsumer, &$sum, &$done): void {
            for ($j = 0; $j < $perConsumer; $j++) {
                $sum += $channel->receive();
                $done++;
            }
        });
    }
    $producer = new Task(static function () use ($channel, $n, &$diagnostics): void {
        for ($i = 0; $i < $n; $i++) {
            $channel->send($i);
        }
        $channel->close();
        $diagnostics['produced'] = $n;
    });

    Loop::get()->run();
    $producer->await();
    foreach ($consumers as $consumer) {
        $consumer->await();
    }
    $diagnostics['consumed'] = $done;
    $diagnostics['checksum'] = $sum;
    $diagnostics['expected_checksum'] = (int) (($n * ($n - 1)) / 2);
    $diagnostics['peak_buffered'] = $channel->getPeakQueueDepth();
    if ($done !== $n || $sum !== $diagnostics['expected_checksum'] || $channel->getQueueDepth() !== 0) {
        throw new RuntimeException('BoundedChannel benchmark did not deliver every item exactly once.');
    }
}

function runFibers(string $impl, int $n, int &$done): void
{
    if ($impl === 'omegaalfa') {
        $tasks = [];
        for ($i = 0; $i < $n; $i++) $tasks[] = new Task(static function () use (&$done): void { Loop::get()->pause(); observeLoopStatsIfFrequent('omegaalfa'); $done++; });
        Loop::get()->run();
        return;
    }
    if ($impl === 'amp') {
        $futures = [];
        for ($i = 0; $i < $n; $i++) $futures[] = Amp\async(static function () use (&$done): void { Amp\delay(0); $done++; });
        \Amp\Future\await($futures);
        return;
    }
    if ($impl === 'fiber_event_loop') {
        $loop = fiberEventLoop();
        for ($i = 0; $i < $n; $i++) {
            $loop->async(static function () use (&$done, $loop): void { $loop->next(); $done++; });
        }
        $loop->run();
        return;
    }
    $defer = schedulerDefer($impl);
    for ($i = 0; $i < $n; $i++) {
        $holder = new stdClass();
        $holder->fiber = new Fiber(static function () use ($holder, $defer, &$done): void {
            $defer(static function () use ($holder, &$done): void { $holder->fiber->resume(); $done++; });
            Fiber::suspend();
        });
        $defer(static function () use ($holder): void { $holder->fiber->start(); });
    }
    schedulerRun($impl);
}

function runTimers(string $impl, int $n, int &$done, array &$latencies): void
{
    $intervals = [0.001, 0.003, 0.005];
    if ($impl === 'amp') {
        $futures = [];
        for ($i = 0; $i < $n; $i++) {
            $interval = $intervals[$i % 3];
            $futures[] = Amp\async(static function () use (&$done, &$latencies, $interval): void {
                $at = hrtime(true) + (int) ($interval * 1e9);
                Amp\delay($interval); $latencies[] = max(0, (hrtime(true) - $at) / 1000); $done++;
            });
        }
        \Amp\Future\await($futures); return;
    }
    if ($impl === 'fiber_event_loop') {
        $loop = fiberEventLoop();
        for ($i = 0; $i < $n; $i++) {
            $interval = $intervals[$i % 3];
            $at = hrtime(true) + (int) ($interval * 1e9);
            $loop->after(static function () use (&$done, &$latencies, $at): void { $latencies[] = max(0, (hrtime(true) - $at) / 1000); $done++; }, $interval);
        }
        $loop->run();
        return;
    }
    $add = timerAdder($impl);
    for ($i = 0; $i < $n; $i++) {
        $at = hrtime(true) + (int) ($intervals[$i % 3] * 1e9);
        $callback = static function () use (&$done, &$latencies, $at, $impl): void { observeLoopStatsIfFrequent($impl); $latencies[] = max(0, (hrtime(true) - $at) / 1000); $done++; };
        $add($intervals[$i % 3], $callback);
    }
    schedulerRun($impl);
}

/** Cancel many long-deadline waits and include delivery/cleanup in elapsed time. */
function runTimerCancellation(string $impl, int $n, int &$done, array &$latencies): void
{
    $cancelAt = null;
    if ($impl === 'fiber_event_loop') {
        $loop = fiberEventLoop();
        $ids = [];
        for ($i = 0; $i < $n; $i++) $ids[] = $loop->after(static function (): void {}, 3600.0);
        $loop->defer(static function () use (&$ids, &$done, &$latencies, &$cancelAt, $loop): void {
            foreach ($ids as $id) {
                $started = hrtime(true);
                $loop->cancel($id);
                $latencies[] = (hrtime(true) - $started) / 1000;
                $done++;
            }
            $cancelAt = hrtime(true);
        });
        $loop->run();
        return;
    }
    if ($impl === 'omegaalfa') {
        $loop = Loop::get();
        $tasks = [];
        for ($i = 0; $i < $n; $i++) {
            $tasks[] = new Task(static function () use (&$latencies, &$cancelAt): void {
                try {
                    Loop::get()->sleep(3600);
                } finally {
                    if ($cancelAt !== null) $latencies[] = (hrtime(true) - $cancelAt) / 1000;
                }
            });
        }
        $loop->defer(static function () use (&$tasks, &$done, &$cancelAt): void {
            $cancelAt = hrtime(true);
            foreach ($tasks as $task) if ($task->cancel()) $done++;
        });
        $loop->run();
        return;
    }

    if ($impl === 'reactphp') {
        $loop = ReactLoop::get();
        $handles = $fibers = [];
        for ($i = 0; $i < $n; $i++) {
            $holder = new stdClass();
            $holder->fiber = new Fiber(static function () use ($loop, $holder, $i, &$handles, &$latencies, &$cancelAt): void {
                $handles[$i] = $loop->addTimer(3600, static function () use ($holder): void {
                    if ($holder->fiber->isSuspended()) $holder->fiber->resume();
                });
                Fiber::suspend();
                if ($cancelAt !== null) $latencies[] = (hrtime(true) - $cancelAt) / 1000;
            });
            $fibers[$i] = $holder->fiber;
            $loop->futureTick(static fn() => $holder->fiber->start());
        }
        $loop->futureTick(static function () use ($loop, &$handles, &$fibers, &$cancelAt, &$done): void {
            $cancelAt = hrtime(true);
            foreach ($handles as $i => $timer) {
                $loop->cancelTimer($timer);
                if ($fibers[$i]->isSuspended()) $fibers[$i]->resume();
                $done++;
            }
        });
        $loop->run();
        return;
    }

    if ($impl === 'revolt') {
        $ids = $suspensions = [];
        for ($i = 0; $i < $n; $i++) {
            $fiber = new Fiber(static function () use ($i, &$ids, &$suspensions, &$latencies, &$cancelAt): void {
                $suspension = EventLoop::getSuspension();
                $suspensions[$i] = $suspension;
                $ids[$i] = EventLoop::delay(3600, static fn() => $suspension->resume());
                try {
                    $suspension->suspend();
                } catch (RuntimeException) {
                    if ($cancelAt !== null) $latencies[] = (hrtime(true) - $cancelAt) / 1000;
                }
            });
            EventLoop::defer(static fn() => $fiber->start());
        }
        EventLoop::defer(static function () use (&$ids, &$suspensions, &$cancelAt, &$done): void {
            $cancelAt = hrtime(true);
            foreach ($ids as $i => $id) {
                EventLoop::cancel($id);
                $suspensions[$i]->throw(new RuntimeException('benchmark cancellation'));
                $done++;
            }
        });
        EventLoop::run();
        return;
    }

    $deferred = new Amp\DeferredCancellation();
    $cancellation = $deferred->getCancellation();
    $futures = [];
    for ($i = 0; $i < $n; $i++) {
        $futures[] = Amp\async(static function () use ($cancellation, &$latencies, &$cancelAt, &$done): void {
            try {
                Amp\delay(3600, true, $cancellation);
            } catch (Amp\CancelledException) {
                if ($cancelAt !== null) $latencies[] = (hrtime(true) - $cancelAt) / 1000;
                $done++;
            }
        });
    }
    $futures[] = Amp\async(static function () use ($deferred, &$cancelAt): void {
        $cancelAt = hrtime(true);
        $deferred->cancel();
    });
    \Amp\Future\await($futures);
}

function runConcurrency(string $impl, int $n, int &$done, array &$latencies): void
{
    if ($impl === 'omegaalfa') {
        $tasks = [];
        for ($i = 0; $i < $n; $i++) { $tasks[] = new Task(static function () use (&$done, &$latencies): void { $at = hrtime(true) + 2_000_000; Loop::get()->sleep(.002); $latencies[] = max(0, (hrtime(true) - $at) / 1000); $done++; }); }
        Loop::get()->run(); return;
    }
    if ($impl === 'amp') {
        $futures = [];
        for ($i = 0; $i < $n; $i++) { $futures[] = Amp\async(static function () use (&$done, &$latencies): void { $at = hrtime(true) + 2_000_000; Amp\delay(.002); $latencies[] = max(0, (hrtime(true) - $at) / 1000); $done++; }); }
        \Amp\Future\await($futures); return;
    }
    if ($impl === 'fiber_event_loop') {
        $loop = fiberEventLoop();
        for ($i = 0; $i < $n; $i++) {
            $loop->async(static function () use (&$done, &$latencies, $loop): void {
                $at = hrtime(true) + 2_000_000;
                $loop->sleep(.002);
                $latencies[] = max(0, (hrtime(true) - $at) / 1000);
                $done++;
            });
        }
        $loop->run();
        return;
    }
    $defer = schedulerDefer($impl);
    for ($i = 0; $i < $n; $i++) {
        $fiber = new Fiber(static function () use ($impl, &$done, &$latencies): void {
            $at = hrtime(true) + 2_000_000;
            if ($impl === 'reactphp') reactDelay(ReactLoop::get(), .002); else revoltDelay(.002);
            $latencies[] = max(0, (hrtime(true) - $at) / 1000); $done++;
        });
        $defer(static fn() => $fiber->start());
    }
    schedulerRun($impl);
}

function runIo(string $impl, int $n, int &$done, array &$latencies): void
{
    $pair = makeSocketPair(); [$reader, $writer] = $pair;
    $sentAt = [];
    if ($impl === 'omegaalfa') {
        $read = new Task(static function () use ($reader, $n, &$done, &$latencies, &$sentAt): void {
            for ($i = 0; $i < $n; $i++) { Loop::get()->waitReadable($reader); $v = fread($reader, 1); if ($v !== 'x') throw new RuntimeException('socket read mismatch'); observeLoopStatsIfFrequent('omegaalfa'); $latencies[] = (hrtime(true) - $sentAt[$i]) / 1000; $done++; }
        });
        $write = new Task(static function () use ($writer, $n, &$sentAt): void { for ($i = 0; $i < $n; $i++) { Loop::get()->waitWritable($writer); $sentAt[$i] = hrtime(true); if (fwrite($writer, 'x') !== 1) throw new RuntimeException('socket write failed'); } });
        $read->await(); $write->await();
    } elseif ($impl === 'fiber_event_loop') {
        $loop = fiberEventLoop();
        $readId = null;
        $readId = $loop->onReadable($reader, static function (string $data) use (&$done, &$latencies, &$sentAt, &$readId, $loop, $n): void {
            if ($data !== 'x') throw new RuntimeException('socket read mismatch');
            $latencies[] = (hrtime(true) - $sentAt[$done]) / 1000;
            $done++;
            if ($done >= $n) $loop->cancel($readId);
        }, 1);
        $writeOne = null;
        $writeIndex = 0;
        $writeOne = static function () use (&$writeOne, &$writeIndex, &$sentAt, $writer, $loop, $n): void {
            if ($writeIndex >= $n) return;
            $sentAt[$writeIndex] = hrtime(true);
            $writeIndex++;
            $loop->onWritable($writer, 'x', static function (int $written, int $total) use (&$writeOne): void { if ($written >= $total) $writeOne(); });
        };
        $writeOne();
        $loop->run();
    } elseif ($impl === 'amp') {
        $a = Amp\async(static function () use ($reader, $n, &$done, &$latencies, &$sentAt): void { for ($i = 0; $i < $n; $i++) { revoltWait($reader, false); if (fread($reader, 1) !== 'x') throw new RuntimeException('socket read mismatch'); $latencies[] = (hrtime(true) - $sentAt[$i]) / 1000; $done++; } });
        $b = Amp\async(static function () use ($writer, $n, &$sentAt): void { for ($i = 0; $i < $n; $i++) { revoltWait($writer, true); $sentAt[$i] = hrtime(true); if (fwrite($writer, 'x') !== 1) throw new RuntimeException('socket write failed'); } });
        \Amp\Future\await([$a, $b]);
    } else {
        $loop = $impl === 'reactphp' ? ReactLoop::get() : null;
        $fiberWait = static function ($stream, bool $write) use ($impl, $loop): void { if ($impl === 'reactphp') reactWait($loop, $stream, $write); else revoltWait($stream, $write); };
        $readerFiber = new Fiber(static function () use ($fiberWait, $reader, $n, &$done, &$latencies, &$sentAt): void { for ($i = 0; $i < $n; $i++) { $fiberWait($reader, false); if (fread($reader, 1) !== 'x') throw new RuntimeException('socket read mismatch'); $latencies[] = (hrtime(true) - $sentAt[$i]) / 1000; $done++; } });
        $writerFiber = new Fiber(static function () use ($fiberWait, $writer, $n, &$sentAt): void { for ($i = 0; $i < $n; $i++) { $fiberWait($writer, true); $sentAt[$i] = hrtime(true); if (fwrite($writer, 'x') !== 1) throw new RuntimeException('socket write failed'); } });
        $defer = schedulerDefer($impl); $defer(static fn() => $readerFiber->start()); $defer(static fn() => $writerFiber->start());
        schedulerRun($impl);
    }
    fclose($reader); fclose($writer);
}

/** Benchmark the Loop's timed-read/timed-write path when readiness wins. */
/** Burst-produce 1,000 operations, then drain with optional async capacity. */
function runBackpressure(string $impl, string $scenario, int &$done, array &$latencies, int &$maxActive): void
{
    if ($impl !== 'omegaalfa') {
        throw new RuntimeException('Backpressure scenarios exercise Omegaalfa Semaphore; other adapters do not expose this API contract.');
    }
    $limit = match ($scenario) {
        'backpressure_unbounded' => null,
        'backpressure_10' => 10,
        'backpressure_50' => 50,
        'backpressure_100' => 100,
        default => throw new RuntimeException('Unknown backpressure case.'),
    };
    $semaphore = $limit === null ? null : new Semaphore($limit);
    $active = 0;
    $tasks = [];
    for ($i = 0; $i < 1_000; $i++) {
        $submittedAt = hrtime(true);
        $tasks[] = new Task(static function () use ($semaphore, &$active, &$maxActive, &$done, &$latencies, $submittedAt): void {
            $operation = static function () use (&$active, &$maxActive, &$done, &$latencies, $submittedAt): void {
                $maxActive = max($maxActive, ++$active);
                Loop::get()->sleep(.001);
                $active--;
                $latencies[] = (hrtime(true) - $submittedAt) / 1000;
                $done++;
            };
            if ($semaphore === null) $operation();
            else $semaphore->withPermit($operation);
        });
    }
    Loop::get()->run();
    foreach ($tasks as $task) $task->await();
}

function runIoTimeout(string $impl, int $n, int &$done, array &$latencies): void
{
    if ($impl !== 'omegaalfa') {
        throw new RuntimeException('io_timeout_200 isolates Omegaalfa timeout overhead; it is not a cross-library semantic comparison.');
    }

    [$reader, $writer] = makeSocketPair();
    $sentAt = [];
    $timeoutSeconds = 1.0;
    $read = new Task(static function () use ($reader, $n, $timeoutSeconds, &$done, &$latencies, &$sentAt): void {
        for ($i = 0; $i < $n; $i++) {
            Loop::get()->waitReadable($reader, $timeoutSeconds);
            if (fread($reader, 1) !== 'x') throw new RuntimeException('socket read mismatch');
            $latencies[] = (hrtime(true) - $sentAt[$i]) / 1000;
            $done++;
        }
    });
    $write = new Task(static function () use ($writer, $n, $timeoutSeconds, &$sentAt): void {
        for ($i = 0; $i < $n; $i++) {
            Loop::get()->waitWritable($writer, $timeoutSeconds);
            $sentAt[$i] = hrtime(true);
            if (fwrite($writer, 'x') !== 1) throw new RuntimeException('socket write failed');
        }
    });
    $read->await();
    $write->await();
    fclose($reader);
    fclose($writer);
}

function runMixed(string $impl, int &$done, array &$latencies, ?float &$maxLag): void
{
    if ($impl === 'omegaalfa') {
        $loop = Loop::get();
        for ($i = 0; $i < 10_000; $i++) $loop->defer(static function () use (&$done): void { observeLoopStatsIfFrequent('omegaalfa'); $done++; });
        for ($i = 0; $i < 1_000; $i++) { $at = hrtime(true) + 1_000_000; $loop->after(.001, static function () use (&$done, &$latencies, &$maxLag, $at): void { observeLoopStatsIfFrequent('omegaalfa'); $lag = max(0, (hrtime(true) - $at) / 1000); $latencies[] = $lag; $maxLag = max($maxLag ?? 0, $lag); $done++; }); }
        $pairs = [];
        for ($i = 0; $i < 150; $i++) { [$r, $w] = makeSocketPair(); $pairs[] = [$r, $w]; $loop->defer(static function () use ($w): void { fwrite($w, 'x'); }); new Task(static function () use ($loop, $r, &$done): void { $loop->waitReadable($r); if (fread($r, 1) === 'x') { observeLoopStatsIfFrequent('omegaalfa'); $done++; } }); }
        $loop->run(); foreach ($pairs as [$r, $w]) { fclose($r); fclose($w); } return;
    }
    $add = schedulerDefer($impl); $timer = timerAdder($impl);
    for ($i = 0; $i < 10_000; $i++) $add(static function () use (&$done): void { $done++; });
    for ($i = 0; $i < 1_000; $i++) { $at = hrtime(true) + 1_000_000; $timer(.001, static function () use (&$done, &$latencies, &$maxLag, $at): void { $lag = max(0, (hrtime(true) - $at) / 1000); $latencies[] = $lag; $maxLag = max($maxLag ?? 0, $lag); $done++; }); }
    $pairs = [];
    for ($i = 0; $i < 150; $i++) { [$r, $w] = makeSocketPair(); $pairs[] = [$r, $w]; $add(static function () use ($w): void { fwrite($w, 'x'); }); $fiber = new Fiber(static function () use ($r, &$done, $impl): void { if ($impl === 'reactphp') { reactWait(ReactLoop::get(), $r, false); $data = fread($r, 1); } elseif ($impl === 'fiber_event_loop') { $data = fiberEventWait(fiberEventLoop(), $r, false); } else { revoltWait($r, false); $data = fread($r, 1); } if ($data === 'x') $done++; }); $add(static fn() => $fiber->start()); }
    schedulerRun($impl); foreach ($pairs as [$r, $w]) { fclose($r); fclose($w); }
}

function runIdle(string $impl, int &$done): void
{
    if ($impl === 'omegaalfa') { $loop = Loop::get(); $loop->after(2.0, static function () use (&$done): void { $done++; }); $loop->run(); return; }
    if ($impl === 'amp') { Amp\async(static function () use (&$done): void { Amp\delay(2.0); $done++; })->await(); return; }
    if ($impl === 'fiber_event_loop') { $loop = fiberEventLoop(); $loop->after(static function () use (&$done): void { $done++; }, 2.0); $loop->run(); return; }
    $timerAdder = timerAdder($impl); $timerAdder(2.0, static function () use (&$done): void { $done++; }); schedulerRun($impl);
}

function runFairness(string $impl, string $scenario, int &$done, array &$latencies, ?float &$maxLag, int &$maxBacklog): void
{
    if (str_contains($scenario, 'concurrency')) { runConcurrency($impl, scenarioCount($scenario), $done, $latencies); return; }
    $duration = str_contains($scenario, 'mixed') ? .15 : .20;
    if (str_contains($scenario, 'mixed')) { runMixed($impl, $done, $latencies, $maxLag); return; }
    $deadline = hrtime(true) + (int) ($duration * 1e9);
    $timerTarget = hrtime(true) + 5_000_000;
    if ($impl === 'omegaalfa') {
        $loop = Loop::get();
        $loop->after(.005, static function () use (&$done, &$latencies, &$maxLag, $timerTarget): void { $lag = max(0, (hrtime(true) - $timerTarget) / 1000); $latencies[] = $lag; $maxLag = max($maxLag ?? 0, $lag); $done++; });
        if (str_contains($scenario, 'read') || str_contains($scenario, 'write')) {
            runFairIoOmega($loop, $scenario, $deadline, $done, $maxBacklog);
        } else {
            $schedule = null; $schedule = static function () use (&$schedule, $loop, $deadline, &$done, &$maxBacklog): void { if (hrtime(true) >= $deadline || $done >= 1_000_000) return; $done++; $maxBacklog = max($maxBacklog, 1); $loop->defer($schedule); };
            $loop->defer($schedule);
        }
        $loop->after($duration, static fn() => $loop->stop()); $loop->run(); return;
    }
    $defer = schedulerDefer($impl); $addTimer = timerAdder($impl);
    $addTimer(.005, static function () use (&$done, &$latencies, &$maxLag, $timerTarget): void { $lag = max(0, (hrtime(true) - $timerTarget) / 1000); $latencies[] = $lag; $maxLag = max($maxLag ?? 0, $lag); $done++; });
    if (str_contains($scenario, 'read') || str_contains($scenario, 'write')) {
        if ($impl === 'fiber_event_loop') {
            runFairIoFiberPackage($scenario, $deadline, $done, $maxBacklog);
            schedulerRun($impl);
            return;
        }
        runFairIoOther($impl, $scenario, $defer, $deadline, $done, $maxBacklog);
    } else {
        $schedule = null; $schedule = static function () use (&$schedule, $defer, $deadline, &$done, &$maxBacklog): void { if (hrtime(true) >= $deadline || $done >= 1_000_000) return; $done++; $maxBacklog = max($maxBacklog, 1); $defer($schedule); };
        $defer($schedule);
    }
    $addTimer($duration, static function (): void {}); schedulerRun($impl);
}

/** Use the package's native watchers for its continuously-ready I/O case. */
function runFairIoFiberPackage(string $scenario, int $deadline, int &$done, int &$maxBacklog): void
{
    $loop = fiberEventLoop();
    $isRead = str_contains($scenario, 'read');
    [$reader, $writer] = makeSocketPair();
    if ($isRead) fwrite($writer, str_repeat('x', 65_536));
    $activeId = null;
    $register = null;
    $register = static function () use (&$register, &$activeId, $loop, $reader, $writer, $isRead, $deadline, &$done, &$maxBacklog): void {
        if (hrtime(true) >= $deadline || $done >= 1_000_000) return;
        if ($isRead) {
            $activeId = $loop->onReadable($reader, static function (string $data) use (&$done, &$maxBacklog): void {
                if ($data !== '') $done++;
                $maxBacklog = max($maxBacklog, 1);
            }, 1);
            return;
        }
        $activeId = $loop->onWritable($writer, 'x', static function (int $written, int $total) use (&$register, $loop, &$done, &$maxBacklog): void {
            if ($written >= $total) {
                $done++;
                $maxBacklog = max($maxBacklog, 1);
                $loop->defer($register);
            }
        });
    };
    $register();
    $loop->after(static function () use (&$activeId, $loop): void { if ($activeId !== null) $loop->cancel($activeId); $loop->stop(); }, max(0.0, ($deadline - hrtime(true)) / 1e9));
    register_shutdown_function(static function () use ($reader, $writer): void { if (is_resource($reader)) fclose($reader); if (is_resource($writer)) fclose($writer); });
}

function runFairIoOmega(Loop $loop, string $scenario, int $deadline, int &$done, int &$maxBacklog): void
{
    $isRead = str_contains($scenario, 'read'); $pair = makeSocketPair(); [$r, $w] = $pair;
    if ($isRead) fwrite($w, str_repeat('x', 65_536));
    $task = new Task(static function () use ($loop, $r, $w, $isRead, $deadline, &$done, &$maxBacklog): void {
        while (hrtime(true) < $deadline && $done < 1_000_000) { $isRead ? $loop->waitReadable($r) : $loop->waitWritable($w); if ($isRead) fread($r, 1); $done++; $maxBacklog = max($maxBacklog, 1); }
    });
    // The parent run() call drives this task and its deadline timer together.
    register_shutdown_function(static function () use ($r, $w): void { if (is_resource($r)) fclose($r); if (is_resource($w)) fclose($w); });
}

function runFairIoOther(string $impl, string $scenario, Closure $defer, int $deadline, int &$done, int &$maxBacklog): void
{
    $pair = makeSocketPair(); [$r, $w] = $pair; $isRead = str_contains($scenario, 'read'); if ($isRead) fwrite($w, str_repeat('x', 65_536));
    $schedule = null;
    $schedule = static function () use (&$schedule, $impl, $defer, $r, $w, $isRead, $deadline, &$done, &$maxBacklog): void {
        if (hrtime(true) >= $deadline || $done >= 1_000_000) return;
        $fiber = new Fiber(static function () use ($impl, $r, $w, $isRead, &$done, &$maxBacklog, &$schedule, $defer): void {
            if ($impl === 'reactphp') { reactWait(ReactLoop::get(), $isRead ? $r : $w, !$isRead); if ($isRead) fread($r, 1); }
            elseif ($impl === 'fiber_event_loop') { fiberEventWait(fiberEventLoop(), $isRead ? $r : $w, !$isRead); }
            else { revoltWait($isRead ? $r : $w, !$isRead); if ($isRead) fread($r, 1); }
            $done++; $maxBacklog = max($maxBacklog, 1); $defer($schedule);
        });
        $defer(static fn() => $fiber->start());
    };
    $schedule();
    $cleanup = static function () use ($r, $w): void { if (is_resource($r)) fclose($r); if (is_resource($w)) fclose($w); };
    register_shutdown_function($cleanup);
}

function runProducer(string $impl, int &$completed, int &$maxBacklog): void
{
    $defer = schedulerDefer($impl); $deadline = hrtime(true) + 100_000_000; $pending = new SplQueue(); $cap = 20_000;
    $producer = null; $consumer = null;
    $consumer = static function () use (&$consumer, $defer, $deadline, $pending, &$completed): void {
        if (hrtime(true) >= $deadline) return;
        if (!$pending->isEmpty()) { ($pending->dequeue())(); $completed++; }
        $defer($consumer);
    };
    $producer = static function () use (&$producer, $defer, $deadline, $pending, $cap, &$maxBacklog): void {
        if (hrtime(true) >= $deadline) return;
        for ($i = 0; $i < 2 && $pending->count() < $cap; $i++) { $pending->enqueue(static function (): void {}); }
        $maxBacklog = max($maxBacklog, $pending->count());
        $defer($producer);
    };
    $defer($consumer); $defer($producer); schedulerRun($impl);
}

function schedulerDefer(string $impl): Closure
{
    if ($impl === 'omegaalfa') { $loop = Loop::get(); return static fn(Closure $cb) => $loop->defer($cb); }
    if ($impl === 'reactphp') { $loop = ReactLoop::get(); return static fn(Closure $cb) => $loop->futureTick($cb); }
    if ($impl === 'fiber_event_loop') { $loop = fiberEventLoop(); return static fn(Closure $cb) => $loop->defer($cb); }
    return static fn(Closure $cb) => EventLoop::defer($cb);
}

function timerAdder(string $impl): Closure
{
    if ($impl === 'omegaalfa') { $loop = Loop::get(); return static fn(float $s, Closure $cb) => $loop->after($s, $cb); }
    if ($impl === 'reactphp') { $loop = ReactLoop::get(); return static fn(float $s, Closure $cb) => $loop->addTimer($s, $cb); }
    if ($impl === 'fiber_event_loop') { $loop = fiberEventLoop(); return static fn(float $s, Closure $cb) => $loop->after($cb, $s); }
    return static fn(float $s, Closure $cb) => EventLoop::delay($s, static fn() => $cb());
}

function schedulerRun(string $impl): void
{
    if ($impl === 'omegaalfa') { Loop::get()->run(); return; }
    if ($impl === 'reactphp') { ReactLoop::get()->run(); return; }
    if ($impl === 'fiber_event_loop') { fiberEventLoop()->run(); return; }
    EventLoop::run();
}

function fiberEventLoop(): FiberEventLoop
{
    static $loop;
    return $loop ??= new FiberEventLoop();
}

function fiberEventWait(FiberEventLoop $loop, mixed $stream, bool $write): ?string
{
    $fiber = Fiber::getCurrent() ?? throw new LogicException('No current Fiber');
    $id = null;
    $data = null;
    $resume = static function (?string $readyData = null) use ($loop, &$id, $fiber, &$data): void {
        $data = $readyData;
        // Defer watcher removal until its driver callback has returned; the
        // package's stream manager still reads the watcher record afterward.
        $loop->defer(static function () use ($loop, &$id): void { if ($id !== null) $loop->cancel($id); });
        if ($fiber->isSuspended()) $fiber->resume();
    };
    if ($write) $id = $loop->onWritable($stream, 'x', static function (int $written, int $total) use ($resume): void { if ($written >= $total) $resume(); });
    else $id = $loop->onReadable($stream, static function (string $readyData) use ($resume): void { $resume($readyData); }, 1);
    Fiber::suspend();
    return $data;
}

function reactWait(LoopInterface $loop, mixed $stream, bool $write): void
{
    $fiber = Fiber::getCurrent() ?? throw new LogicException('No current Fiber');
    $callback = static function () use ($loop, $stream, $write, $fiber): void { $write ? $loop->removeWriteStream($stream) : $loop->removeReadStream($stream); if ($fiber->isSuspended()) $fiber->resume(); };
    $write ? $loop->addWriteStream($stream, $callback) : $loop->addReadStream($stream, $callback);
    Fiber::suspend();
}

function revoltWait(mixed $stream, bool $write): void
{
    $suspension = EventLoop::getSuspension();
    $id = $write ? EventLoop::onWritable($stream, static fn(string $id) => $suspension->resume()) : EventLoop::onReadable($stream, static fn(string $id) => $suspension->resume());
    try { $suspension->suspend(); } finally { EventLoop::cancel($id); }
}

function reactDelay(LoopInterface $loop, float $seconds): void
{
    $fiber = Fiber::getCurrent() ?? throw new LogicException('No current Fiber');
    $timer = $loop->addTimer($seconds, static function () use ($fiber): void { if ($fiber->isSuspended()) $fiber->resume(); });
    Fiber::suspend();
}

function revoltDelay(float $seconds): void
{
    $suspension = EventLoop::getSuspension();
    $id = EventLoop::delay($seconds, static fn() => $suspension->resume());
    try { $suspension->suspend(); } finally { EventLoop::cancel($id); }
}

function makeSocketPair(): array
{
    if (!function_exists('stream_socket_pair')) throw new RuntimeException('stream_socket_pair unavailable');
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) throw new RuntimeException('Unable to create local socket pair');
    foreach ($pair as $stream) { stream_set_blocking($stream, false); stream_set_read_buffer($stream, 0); stream_set_write_buffer($stream, 0); }
    return $pair;
}

function observeLoopStatsIfFrequent(string $implementation): void
{
    global $statsMode;
    if ($implementation === 'omegaalfa' && $statsMode === 'frequent') {
        observeLoopStats();
    }
}

function observeLoopStats(): void
{
    global $diagnostics;
    $loop = Loop::get();
    if (method_exists($loop, 'getStats')) {
        $loop->getStats();
        $diagnostics['stats_calls'] = ($diagnostics['stats_calls'] ?? 0) + 1;
    }
}

function usageUserMs(array $usage): float { return (($usage['ru_utime.tv_sec'] ?? 0) * 1_000_000 + ($usage['ru_utime.tv_usec'] ?? 0)) / 1000; }
function usageMs(array $usage): float { return usageUserMs($usage) + ((($usage['ru_stime.tv_sec'] ?? 0) * 1_000_000 + ($usage['ru_stime.tv_usec'] ?? 0)) / 1000); }
function percentile(array $values, float $p): float { if ($values === []) return 0.0; sort($values, SORT_NUMERIC); return (float) $values[(int) ceil(count($values) * $p) - 1]; }
