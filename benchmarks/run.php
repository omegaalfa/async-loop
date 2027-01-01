<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

const ALL_IMPLEMENTATIONS = ['omegaalfa', 'reactphp', 'revolt', 'amp', 'fiber_event_loop'];

$options = getopt('', ['profile::', 'scenario::', 'rounds::', 'timeout::', 'output::', 'implementations::', 'no-xdebug', 'merge']);
$profile = (string) ($options['profile'] ?? 'full');
if (!in_array($profile, ['full', 'quick'], true)) {
    fwrite(STDERR, "--profile must be 'quick' or 'full'.\n");
    exit(2);
}
$rounds = (int) ($options['rounds'] ?? ($profile === 'quick' ? 3 : 10));
$rounds = $profile === 'quick' ? max(1, $rounds) : max(10, $rounds);
$timeout = max(1, (int) ($options['timeout'] ?? 30));
$implementationArg = (string) ($options['implementations'] ?? implode(',', ALL_IMPLEMENTATIONS));
$implementations = array_values(array_unique(explode(',', $implementationArg)));
$unknownImplementations = array_diff($implementations, ALL_IMPLEMENTATIONS);
if ($implementations === [] || $unknownImplementations !== []) {
    fwrite(STDERR, 'Unknown or empty implementation list. Choose from: ' . implode(', ', ALL_IMPLEMENTATIONS) . PHP_EOL);
    exit(2);
}
$noXdebug = isset($options['no-xdebug']);
$quickScenarios = ['callbacks_10000', 'fibers_1000', 'timers_1000', 'io', 'concurrency_100', 'mixed'];
$scenarioArg = (string) ($options['scenario'] ?? ($profile === 'quick' ? implode(',', $quickScenarios) : 'all'));
$allScenarios = [
    'callbacks_1000', 'callbacks_10000', 'callbacks_100000',
    'fibers_1000', 'fibers_10000', 'timers_1000', 'timers_10000', 'timer_cancel_1000', 'io',
    'io_200', 'io_1000', 'io_5000',
    'concurrency_100', 'concurrency_500', 'concurrency_1000', 'mixed', 'idle',
    'fair_callbacks', 'fair_timers', 'fair_read', 'fair_write', 'fair_mixed',
    'fair_concurrency_100', 'fair_concurrency_500', 'fair_concurrency_1000',
    'producer', 'channel_100000', 'stats_callbacks_10000',
];
$scenarios = $scenarioArg === 'all' ? $allScenarios : explode(',', $scenarioArg);
$backpressureScenarios = ['backpressure_unbounded', 'backpressure_10', 'backpressure_50', 'backpressure_100'];
$unknown = array_diff($scenarios, [...$allScenarios, 'io_timeout_200', ...$backpressureScenarios]);
if ($unknown !== []) {
    fwrite(STDERR, 'Unknown scenario(s): ' . implode(', ', $unknown) . PHP_EOL);
    exit(2);
}
if (array_intersect($scenarios, $backpressureScenarios) !== [] && $implementations !== ['omegaalfa']) {
    fwrite(STDERR, 'Backpressure cases require --implementations=omegaalfa; other adapters do not share this semaphore contract.' . PHP_EOL);
    exit(2);
}
if (array_intersect($scenarios, ['channel_100000', 'stats_callbacks_10000']) !== [] && $implementations !== ['omegaalfa']) {
    fwrite(STDERR, 'Channel and Loop stats cases are Omegaalfa-only.' . PHP_EOL);
    exit(2);
}

$worker = __DIR__ . '/worker.php';
$observations = [];
$failures = [];
$orderIndex = 0;
foreach ($scenarios as $scenarioIndex => $scenario) {
    // Warm up each scenario/implementation in a disposable process.
    foreach ($implementations as $implementation) {
        $result = runChild($worker, $scenario, $implementation, true, $timeout, $noXdebug);
        if ($result['exit'] !== 0 || !($result['result']['valid'] ?? false)) {
            $failures[] = failure($scenario, $implementation, 'warmup', $result);
        }
    }

    for ($round = 0; $round < $rounds; $round++) {
        $offset = ($round + $scenarioIndex) % count($implementations);
        $order = array_merge(array_slice($implementations, $offset), array_slice($implementations, 0, $offset));
        foreach ($order as $implementation) {
            $result = runChild($worker, $scenario, $implementation, false, $timeout, $noXdebug);
            if ($result['exit'] !== 0 || !($result['result']['valid'] ?? false)) {
                $failures[] = failure($scenario, $implementation, $round, $result);
                continue;
            }
            $observations[$scenario][$implementation][] = $result['result'];
        }
        $orderIndex++;
    }
    fwrite(STDERR, sprintf("[%s] completed %d/%d rounds\n", $scenario, $rounds, $rounds));
}

$report = [
    'metadata' => metadata($rounds, $timeout, $profile, $implementations, $noXdebug),
    'scenarios' => $observations,
    'failures' => $failures,
];
$outputDir = dirname(__DIR__) . '/benchmarks/results';
if (!is_dir($outputDir) && !mkdir($outputDir, 0777, true) && !is_dir($outputDir)) {
    throw new RuntimeException('Unable to create result directory.');
}
$defaultOutput = $profile === 'quick' ? 'quick' : 'latest';
$outputName = (string) ($options['output'] ?? $defaultOutput);
$jsonPath = $outputDir . '/' . $outputName . '.json';
$markdownPath = $outputDir . '/' . $outputName . '.md';
if (isset($options['merge']) && is_file($jsonPath)) {
    $previous = json_decode((string) file_get_contents($jsonPath), true, flags: JSON_THROW_ON_ERROR);
    $report['scenarios'] = array_replace($previous['scenarios'] ?? [], $report['scenarios']);
    $report['failures'] = array_values(array_filter(
        $previous['failures'] ?? [],
        static fn(array $failure): bool => !in_array($failure['scenario'], $scenarios, true),
    ));
    array_push($report['failures'], ...$failures);
}
file_put_contents($jsonPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
file_put_contents($markdownPath, renderMarkdown($report));
fwrite(STDOUT, "JSON: {$jsonPath}\nMarkdown: {$markdownPath}\n");
if ($failures !== []) {
    fwrite(STDERR, count($failures) . " process run(s) failed; those observations were excluded. See JSON failures.\n");
    exit(1);
}

/** @return array{exit:int,result:array<string,mixed>,stdout:string,stderr:string} */
function runChild(string $worker, string $scenario, string $implementation, bool $warmup, int $timeout, bool $noXdebug): array
{
    $command = $noXdebug
        ? [PHP_BINARY, '-n', '-d', 'extension=sockets', $worker, $scenario, $implementation, $warmup ? '1' : '0']
        : [PHP_BINARY, $worker, $scenario, $implementation, $warmup ? '1' : '0'];
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        return ['exit' => 127, 'result' => [], 'stdout' => '', 'stderr' => 'proc_open failed'];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $deadline = hrtime(true) + $timeout * 1_000_000_000;
    $exit = -1;
    while (true) {
        $out .= stream_get_contents($pipes[1]);
        $err .= stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exit = $status['exitcode'];
            break;
        }
        if (hrtime(true) >= $deadline) {
            proc_terminate($process, 9);
            $err .= "\nExternal timeout after {$timeout}s";
            $exit = 124;
            break;
        }
        usleep(10_000); // supervisor only; not part of child measurements
    }
    $out .= stream_get_contents($pipes[1]);
    $err .= stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $close = proc_close($process);
    if ($exit < 0 && $close >= 0) {
        $exit = $close;
    }
    $decoded = json_decode(trim($out), true);
    return ['exit' => $exit, 'result' => is_array($decoded) ? $decoded : [], 'stdout' => $out, 'stderr' => $err];
}

function failure(string $scenario, string $implementation, int|string $round, array $result): array
{
    return compact('scenario', 'implementation', 'round') + ['exit' => $result['exit'], 'stderr' => $result['stderr'], 'stdout' => $result['stdout']];
}

function metadata(int $rounds, int $timeout, string $profile, array $implementations, bool $noXdebug): array
{
    $installed = json_decode((string) file_get_contents(dirname(__DIR__) . '/vendor/composer/installed.json'), true);
    $packages = [];
    foreach (($installed['packages'] ?? []) as $package) {
        if (in_array($package['name'] ?? '', ['react/event-loop', 'revolt/event-loop', 'amphp/amp', 'omegaalfa/fiber-event-loop'], true)) {
            $packages[$package['name']] = ['version' => $package['pretty_version'] ?? $package['version'], 'reference' => $package['source']['reference'] ?? null];
        }
    }
    exec(escapeshellarg(PHP_BINARY) . ' --ri xdebug 2>/dev/null', $xdebugOutput, $xdebugExit);
    return [
        'date_utc' => gmdate(DATE_ATOM), 'php' => PHP_VERSION, 'sapi' => PHP_SAPI,
        'os' => php_uname(), 'architecture' => php_uname('m'), 'rounds' => $rounds, 'profile' => $profile,
        'implementations' => $implementations, 'no_xdebug_mode' => $noXdebug,
        'warmup_processes_per_case' => 1, 'external_timeout_seconds' => $timeout,
        'xdebug_loaded' => $noXdebug ? false : extension_loaded('xdebug'),
        'parent_xdebug_loaded' => extension_loaded('xdebug'), 'opcache_cli' => ini_get('opcache.enable_cli'),
        'sockets_extension' => extension_loaded('sockets'),
        'packages' => $packages, 'revolt_driver' => getenv('REVOLT_DRIVER') ?: 'auto',
        'react_loop_class' => class_exists(\React\EventLoop\Loop::class) ? \React\EventLoop\Loop::get()::class : null,
        'revolt_driver_class' => class_exists(\Revolt\EventLoop::class) ? \Revolt\EventLoop::getDriver()::class : null,
    ];
}

function renderMarkdown(array $report): string
{
    $md = "# Event loop benchmark results\n\n";
    $invalidScenarios = array_fill_keys(array_column($report['failures'], 'scenario'), true);
    $m = $report['metadata'];
    $md .= sprintf("Generated %s; profile `%s`; PHP %s (%s, %s); Xdebug: %s; rounds: %d plus isolated warm-up; React loop: `%s`; Revolt driver: `%s` (`%s`).\n\n", $m['date_utc'], $m['profile'], $m['php'], $m['os'], $m['architecture'], $m['xdebug_loaded'] ? 'loaded' : 'not loaded', $m['rounds'], $m['react_loop_class'], $m['revolt_driver'], $m['revolt_driver_class']);
    $md .= "Every cell summarizes valid isolated child processes. Failed processes are excluded and listed below. Times are milliseconds; CPU is user+system CPU milliseconds; memory is peak MiB.\n\n";
    foreach ($report['scenarios'] as $scenario => $implementations) {
        $md .= "## `{$scenario}`\n\n";
        if (isset($invalidScenarios[$scenario])) {
            $md .= "**Invalid: at least one isolated process failed; no performance classification is reported.**\n\n";
            continue;
        }
        $md .= "| Implementation | n | mean ms | median ms | SD ms | ops/s (vs Loop) | ns/op | p50 µs | p95 µs | p99 µs | max lag µs | user CPU ms | system CPU ms | max peak MiB | avg completed | errors |\n|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|\n";
        foreach ($m['implementations'] as $implementation) {
            $rows = $implementations[$implementation] ?? [];
            if ($rows === []) { continue; }
            $elapsed = array_column($rows, 'elapsed_ms');
            $rate = array_column($rows, 'throughput_ops_s');
            $cpu = array_column($rows, 'cpu_ms');
            $userCpu = array_column($rows, 'user_cpu_ms');
            $systemCpu = array_column($rows, 'system_cpu_ms');
            $memory = array_column($rows, 'peak_memory_mib');
            $cost = array_column($rows, 'cost_ns_per_op');
            $latencies = array_merge(...array_map(static fn(array $r): array => $r['latencies_us'] ?? [], $rows));
            $lag = array_column($rows, 'max_lag_us');
            $r = $rows[0];
            $baseRate = mean(array_column($implementations['omegaalfa'] ?? [], 'throughput_ops_s'));
            $delta = $implementation === 'omegaalfa' || $baseRate <= 0 ? 'baseline' : sprintf('%+.1f%%', (mean($rate) / $baseRate - 1) * 100);
            $md .= sprintf("| %s | %d | %.3f | %.3f | %.3f | %.0f (%s) | %s | %s | %s | %s | %s | %.2f | %.2f | %.2f | %.0f | %d |\n", $implementation, count($rows), mean($elapsed), median($elapsed), stdev($elapsed), mean($rate), $delta, meanCell(array_filter($cost, static fn($x) => $x !== null)), percentileCell($latencies, .50), percentileCell($latencies, .95), percentileCell($latencies, .99), maxCell(array_filter($lag, static fn($x) => $x !== null)), mean($userCpu), mean($systemCpu), $memory === [] ? 0 : max($memory), mean(array_column($rows, 'completed')), (int) $r['errors']);
        }
        if (str_starts_with($scenario, 'backpressure_')) {
            $peaks = [];
            foreach ($implementations as $rows) foreach ($rows as $row) $peaks[] = $row['max_active_operations'] ?? 0;
            $md .= sprintf("Peak simultaneously active operations: %d.\n\n", $peaks === [] ? 0 : max($peaks));
        }
        $md .= "\n";
    }
    if ($report['failures'] !== []) {
        $md .= "## Failed runs\n\n";
        foreach ($report['failures'] as $failure) {
            $md .= sprintf("* `%s` / `%s` / round `%s`: exit %d — %s\n", $failure['scenario'], $failure['implementation'], (string) $failure['round'], $failure['exit'], trim($failure['stderr']));
        }
        $md .= "\n";
    }
    $md .= "## Package versions\n\n";
    foreach ($m['packages'] as $name => $package) { $md .= sprintf("* `%s`: `%s` (%s)\n", $name, $package['version'], $package['reference'] ?? 'no source reference'); }
    $md .= "\n## Interpretation\n\nCompare only scenarios with matching completion counts and note each adapter's abstraction level. p50/p95/p99 aggregate observed individual latency samples across rounds. Timer/I/O latency is measured from target deadline to callback/Fiber resumption; scenarios without an event timestamp report `n/a`. `ns/op` divides end-to-end wall time by completed operations, so it includes creation/registration where the public API combines those costs. The producer case's pending cap is an experimental bound. See [README](../README.md) for semantic differences and environment caveats.\n";
    return $md;
}

function mean(array $values): float { return $values === [] ? 0.0 : array_sum($values) / count($values); }
function meanCell(array $values): string { return $values === [] ? 'n/a' : sprintf('%.2f', mean($values)); }
function maxCell(array $values): string { return $values === [] ? 'n/a' : sprintf('%.2f', max($values)); }
function percentileCell(array $values, float $p): string { return $values === [] ? 'n/a' : sprintf('%.2f', percentile($values, $p)); }
function median(array $values): float { sort($values, SORT_NUMERIC); $n = count($values); return $n === 0 ? 0.0 : ($n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2); }
function stdev(array $values): float { if (count($values) < 2) return 0.0; $avg = mean($values); return sqrt(array_sum(array_map(static fn($v) => ($v - $avg) ** 2, $values)) / (count($values) - 1)); }
function percentile(array $values, float $p): float { if ($values === []) return 0.0; sort($values, SORT_NUMERIC); return (float) $values[(int) ceil($p * count($values)) - 1]; }
