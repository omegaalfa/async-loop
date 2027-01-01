<?php

declare(strict_types=1);

use Omegaalfa\Loop\PollDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IoInterruptionTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function signals(): iterable
    {
        if (!defined('SIGTERM') || !defined('SIGINT')) {
            yield 'unsupported' => ['select', 0];
            return;
        }

        foreach (['select', 'poll'] as $driver) {
            yield "$driver-term" => [$driver, SIGTERM];
            yield "$driver-int" => [$driver, SIGINT];
        }
    }

    #[DataProvider('signals')]
    public function testInterruptedWaitRunsDeferredWorkAndKeepsReader(string $driver, int $signal): void
    {
        if (
            PHP_OS_FAMILY !== 'Linux' || !is_readable('/proc/self/status')
            || !function_exists('proc_open') || !function_exists('pcntl_async_signals')
            || ($driver === 'poll' && !PollDriver::isAvailable())
        ) {
            self::markTestSkipped('Requires Linux procfs, process control and the requested driver.');
        }

        // Only the next scheduler tick can make the reader ready. Retrying the
        // native wait inside the driver would exhaust the read deadline.
        $source = <<<'CODE'
        require 'vendor/autoload.php';
        use Omegaalfa\Loop\{Loop, PollDriver, StreamSelectDriver};
        use function Omegaalfa\Loop\async;

        $loop = Loop::get($argv[1] === 'poll' ? new PollDriver() : new StreamSelectDriver());
        [$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($read, false);
        pcntl_async_signals(true);
        pcntl_signal((int) $argv[2], static function () use ($loop, $write): void {
            $loop->defer(static fn () => fwrite($write, '!'));
        });
        $task = async(static function () use ($loop, $read) {
            echo "ready\n";
            $loop->waitReadable($read, 2);
            return fread($read, 1);
        });
        $loop->run();
        $s = $loop->getStats();
        echo json_encode([$task->await(), $s['io_events'], $s['io']['read_watches'],
            $s['io']['pending_events'], $s['timers']['active'], $s['tasks']['active']]);
        CODE;

        $child = proc_open(
            [PHP_BINARY, '-r', $source, $driver, (string) $signal],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__)
        );
        self::assertIsResource($child);
        try {
            stream_set_timeout($pipes[1], 4);
            self::assertSame("ready\n", fgets($pipes[1]));
            // Synchronize with a sleeping child instead of guessing when wait() starts.
            $pid = proc_get_status($child)['pid'];
            $until = hrtime(true) + 1_000_000_000;
            do {
                $state = file_get_contents("/proc/$pid/status");
                if ($state === false || str_contains($state, "State:\tS")) {
                    break;
                }
                usleep(1000);
            } while (hrtime(true) < $until);
            self::assertIsString($state);
            self::assertStringContainsString("State:\tS", $state);
            self::assertTrue(proc_terminate($child, $signal));
            $result = stream_get_contents($pipes[1]);
            self::assertTrue(feof($pipes[1]));
            self::assertSame('', stream_get_contents($pipes[2]));
        } finally {
            if (!feof($pipes[1])) {
                proc_terminate($child, SIGKILL);
            }
            $exit = proc_close($child);
        }
        self::assertSame(0, $exit);
        self::assertSame('["!",1,0,0,0,0]', $result);
    }
}
