<?php

declare(strict_types=1);

use Omegaalfa\Loop\Loop;
use PHPUnit\Framework\TestCase;

final class LoopShutdownTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
    }

    public function testStopReturnsAfterCurrentCallbackAndLoopCanRunAgain(): void
    {
        $loop = Loop::get();
        $events = [];
        $loop->defer(function () use ($loop, &$events): void {
            $events[] = 'stop';
            $loop->stop();
        });
        $loop->defer(function () use (&$events): void {
            $events[] = 'next';
        });

        $loop->run();
        self::assertSame(['stop'], $events);

        // stop is scoped to one run; queued work remains schedulable.
        $loop->run();
        self::assertSame(['stop', 'next'], $events);
    }

    public function testShutdownAliasStopsTimerDrivenRun(): void
    {
        $loop = Loop::get();
        $started = hrtime(true);
        $loop->after(0.02, static function () use ($loop): void {
            $loop->shutdown();
        });

        $loop->run();

        self::assertGreaterThanOrEqual(15_000_000, hrtime(true) - $started);
        self::assertLessThan(500_000_000, hrtime(true) - $started);
    }

    public function testIdleTimerWaitUsesNegligibleProcessCpu(): void
    {
        if (!function_exists('getrusage')) {
            self::markTestSkipped('getrusage() is unavailable on this platform.');
        }

        $loop = Loop::get();
        $before = getrusage();
        $loop->after(0.2, static function (): void {
        });
        $started = hrtime(true);
        $loop->run();
        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        $after = getrusage();
        if ($before === false || $after === false) {
            self::markTestSkipped('getrusage() returned no usage data.');
        }
        $cpu = $this->userCpuSeconds($after) - $this->userCpuSeconds($before);

        self::assertGreaterThanOrEqual(0.18, $elapsed);
        self::assertLessThan(0.05, $cpu, 'Idle timer wait consumed too much user CPU.');
    }

    /** @param array<int|string, mixed>|false $usage */
    private function userCpuSeconds(array|false $usage): float
    {
        if ($usage === false
            || !isset($usage['ru_utime.tv_sec'], $usage['ru_utime.tv_usec'])
            || !is_int($usage['ru_utime.tv_sec'])
            || !is_int($usage['ru_utime.tv_usec'])
        ) {
            self::fail('getrusage() returned incomplete data.');
        }

        return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1_000_000;
    }
}
