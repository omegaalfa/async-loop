<?php

declare(strict_types=1);

/*
 * Usage:
 *   php benchmarks/poll_driver.php [sizes...] [--runs=10] [--cycles=200] [--scenario=read|churn|all]
 *
 *   php benchmarks/poll_driver.php 500 1000 2000 --runs=10 --cycles=200
 *   taskset -c 2 php benchmarks/poll_driver.php 2000 --scenario=churn
 *
 * Scenarios:
 *   read  – one registerRead per stream, 3% of streams receive data per cycle (idle-heavy server).
 *   churn – same, plus registerWrite → wait → removeWrite on the active streams every cycle
 *           (exercises modifyEvents and the read+write shared-watcher path).
 *
 * Sockets are created once per size and reused by every driver and run, so connect/accept
 * cost and fd numbering are identical for all drivers. Driver order alternates per run to
 * cancel warm-up / ordering bias.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Omegaalfa\Loop\IoDriver;
use Omegaalfa\Loop\PollDriver;
use Omegaalfa\Loop\StreamSelectDriver;

const STRIDE = 33;                  // ~3% of streams active per cycle
const CYCLE_DEADLINE_NS = 2_000_000_000;

[$sizes, $options] = parseArgs(array_slice($argv, 1));
$runs = max(1, (int) ($options['runs'] ?? 10));
$cycles = max(1, (int) ($options['cycles'] ?? 200));
$scenarios = match ($options['scenario'] ?? 'all') {
    'read' => ['read'],
    'churn' => ['churn'],
    default => ['read', 'churn'],
};

$drivers = array_filter([
    'poll' => PollDriver::isAvailable() ? PollDriver::class : null,
    'select' => StreamSelectDriver::class,
]);

$report = [
    'php' => PHP_VERSION,
    'os' => php_uname(),
    'runs' => $runs,
    'cycles' => $cycles,
    'payload_ratio' => round(1 / STRIDE, 3),
    'results' => [],
];

foreach ($sizes as $size) {
    $fixture = openFixture($size);
    try {
        foreach ($scenarios as $scenario) {
            $samples = array_fill_keys(array_keys($drivers), []);
            $errors = [];

            // Warm-up: one untimed run per driver.
            foreach ($drivers as $name => $class) {
                try {
                    runOnce($fixture, $class, $scenario, min($cycles, 20));
                } catch (Throwable $e) {
                    $errors[$name] = $e->getMessage();
                }
            }

            for ($run = 0; $run < $runs; $run++) {
                $order = $run % 2 === 0 ? $drivers : array_reverse($drivers, true);
                foreach ($order as $name => $class) {
                    if (isset($errors[$name])) {
                        continue;
                    }
                    try {
                        $samples[$name][] = runOnce($fixture, $class, $scenario, $cycles);
                    } catch (Throwable $e) {
                        $errors[$name] = $e->getMessage();
                    }
                }
            }

            foreach ($drivers as $name => $_) {
                $report['results'][$size][$scenario][$name] = isset($errors[$name])
                    ? ['available' => false, 'error' => $errors[$name]]
                    : summarize($samples[$name]);
            }

            $poll = $report['results'][$size][$scenario]['poll']['ops_per_second']['median'] ?? null;
            $select = $report['results'][$size][$scenario]['select']['ops_per_second']['median'] ?? null;
            if ($poll !== null && $select !== null) {
                $report['results'][$size][$scenario]['poll_vs_select'] = round($poll / $select, 3);
            }
        }
    } finally {
        closeFixture($fixture);
    }
}

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;

// ---------------------------------------------------------------------------

/**
 * @param list<string> $args
 * @return array{list<int>, array<string, string>}
 */
function parseArgs(array $args): array
{
    $sizes = [];
    $options = [];
    foreach ($args as $arg) {
        if (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m)) {
            $options[$m[1]] = $m[2];
        } elseif (ctype_digit($arg)) {
            $sizes[] = (int) $arg;
        } else {
            fwrite(STDERR, "Ignoring unknown argument: {$arg}\n");
        }
    }
    return [$sizes === [] ? [500, 1000, 2000] : $sizes, $options];
}

/** @return array{server: resource, clients: list<resource>, accepted: list<resource>} */
function openFixture(int $size): array
{
    $context = stream_context_create(['socket' => ['backlog' => max(128, $size)]]);
    $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
    if ($server === false) {
        throw new RuntimeException("Unable to create loopback server: {$error} ({$errno})");
    }
    $address = stream_socket_get_name($server, false)
        ?: throw new RuntimeException('Unable to determine loopback server address.');

    $clients = [];
    $accepted = [];
    for ($i = 0; $i < $size; $i++) {
        $client = stream_socket_client("tcp://{$address}", $errno, $error, 5)
            ?: throw new RuntimeException("Unable to open client {$i}: {$error} ({$errno})");
        stream_set_blocking($client, false);
        $clients[] = $client;

        // Accept right away so client[i] <-> accepted[i] are guaranteed to be the same connection.
        $connection = @stream_socket_accept($server, 1)
            ?: throw new RuntimeException("Timed out accepting client {$i}.");
        stream_set_blocking($connection, false);
        $accepted[] = $connection;
    }

    return ['server' => $server, 'clients' => $clients, 'accepted' => $accepted];
}

function closeFixture(array $fixture): void
{
    array_map(fclose(...), $fixture['accepted']);
    array_map(fclose(...), $fixture['clients']);
    fclose($fixture['server']);
}

/**
 * @param class-string<IoDriver> $driverClass
 * @return array{ops_per_second: float, median_us: float, p95_us: float, p99_us: float, operations: int}
 */
function runOnce(array $fixture, string $driverClass, string $scenario, int $cycles): array
{
    ['clients' => $clients, 'accepted' => $accepted] = $fixture;
    $size = count($accepted);

    /** @var IoDriver $driver */
    $driver = new $driverClass();
    try {
        foreach ($accepted as $i => $stream) {
            $driver->registerRead((int) $stream, $i + 1, $stream);
        }

        $latencies = [];
        $operations = 0;
        $start = hrtime(true);

        for ($cycle = 0; $cycle < $cycles; $cycle++) {
            $selected = range($cycle % STRIDE, $size - 1, STRIDE);

            if ($scenario === 'churn') {
                $operations += churnWrites($driver, $accepted, $selected);
            }

            // Per-operation latency: timestamp each write individually.
            $sentAt = [];
            foreach ($selected as $i) {
                $sentAt[$i] = hrtime(true);
                fwrite($clients[$i], 'x') !== false
                    ?: throw new RuntimeException("Unable to write client {$i}.");
            }

            $deadline = hrtime(true) + CYCLE_DEADLINE_NS;
            while ($sentAt !== []) {
                foreach ($driver->wait(100_000_000) as $event) {
                    if ($event->operation !== 'read' || $event->error !== null) {
                        continue;
                    }
                    $index = $event->generation - 1;
                    if (!isset($sentAt[$index])) {
                        continue;
                    }
                    fread($accepted[$index], 16);
                    $latencies[] = (hrtime(true) - $sentAt[$index]) / 1000;
                    unset($sentAt[$index]);
                    $operations++;
                }
                if (hrtime(true) > $deadline) {
                    throw new RuntimeException(sprintf(
                        'Cycle %d (%s): %d read events never arrived — read interest lost?',
                        $cycle,
                        $scenario,
                        count($sentAt),
                    ));
                }
            }
        }

        $elapsedNs = hrtime(true) - $start;
        sort($latencies);

        return [
            'ops_per_second' => $operations / ($elapsedNs / 1e9),
            'median_us' => percentile($latencies, .50),
            'p95_us' => percentile($latencies, .95),
            'p99_us' => percentile($latencies, .99),
            'operations' => $operations,
        ];
    } finally {
        $driver->clear();
    }
}

/**
 * registerWrite → wait for writability → removeWrite on streams that also hold a read wait.
 * A driver that drops the read interest on removeWrite will fail the read phase afterwards.
 *
 * @param list<resource> $accepted
 * @param list<int>      $selected
 */
function churnWrites(IoDriver $driver, array $accepted, array $selected): int
{
    $pending = [];
    foreach ($selected as $i) {
        $driver->registerWrite((int) $accepted[$i], $i + 1, $accepted[$i]);
        $pending[$i] = true;
    }

    $deadline = hrtime(true) + CYCLE_DEADLINE_NS;
    while ($pending !== []) {
        foreach ($driver->wait(100_000_000) as $event) {
            if ($event->operation === 'write' && $event->error === null) {
                unset($pending[$event->generation - 1]);
            }
        }
        if (hrtime(true) > $deadline) {
            throw new RuntimeException(count($pending) . ' write events never arrived.');
        }
    }

    foreach ($selected as $i) {
        $driver->removeWrite((int) $accepted[$i], $i + 1);
    }

    return count($selected);
}

/**
 * @param list<array{ops_per_second: float, median_us: float, p95_us: float, p99_us: float, operations: int}> $samples
 */
function summarize(array $samples): array
{
    $stat = static function (string $key) use ($samples): array {
        $values = array_column($samples, $key);
        sort($values);
        return [
            'median' => round(percentile($values, .5), 3),
            'min' => round($values[0], 3),
            'max' => round($values[array_key_last($values)], 3),
        ];
    };

    return [
        'available' => true,
        'operations_per_run' => $samples[0]['operations'],
        'ops_per_second' => $stat('ops_per_second'),
        'latency_median_us' => $stat('median_us'),
        'latency_p95_us' => $stat('p95_us'),
        'latency_p99_us' => $stat('p99_us'),
    ];
}

/** @param list<float|int> $sorted */
function percentile(array $sorted, float $p): float
{
    return $sorted === [] ? 0.0 : (float) $sorted[max(0, (int) ceil(count($sorted) * $p) - 1)];
}
