<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\Task;

$rounds = (int) ($argv[1] ?? 25);
$callbackCount = (int) ($argv[2] ?? 10_000);
$streamCount = (int) ($argv[3] ?? 1);
$timerLatencies = [];
$ioLatencies = [];
$totalTimes = [];
$loopInstance = new ReflectionProperty(Loop::class, 'instance');

for ($round = 0; $round < $rounds; $round++) {
    $loopInstance->setValue(null, null);
    $loop = Loop::get();
    $pairs = [];
    $readerTasks = [];
    $ioReadyAt = [];
    for ($i = 0; $i < $streamCount; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('stream_socket_pair() is unavailable.');
        }
        [$reader, $writer] = $pair;
        stream_set_blocking($reader, false);
        stream_set_blocking($writer, false);
        $pairs[] = $pair;
        $readerTasks[] = new Task(static function () use ($loop, $reader, $i, &$ioReadyAt): void {
            $loop->waitReadable($reader);
            $ioReadyAt[$i] = hrtime(true);
            fread($reader, 1);
        });
    }
    $loop->defer(static fn() => $loop->stop());
    $loop->run();

    $timerReadyAt = null;
    for ($i = 0; $i < $callbackCount; $i++) {
        $loop->defer(static function (): void {});
    }
    foreach ($pairs as [, $writer]) {
        fwrite($writer, 'x');
    }
    $measuredAt = hrtime(true);
    $loop->after(0.0, static function () use (&$timerReadyAt): void {
        $timerReadyAt = hrtime(true);
    });

    $started = hrtime(true);
    $loop->run();
    $finished = hrtime(true);

    $timerLatencies[] = ($timerReadyAt - $measuredAt) / 1_000;
    foreach ($ioReadyAt as $readyAt) {
        $ioLatencies[] = ($readyAt - $measuredAt) / 1_000;
    }
    $totalTimes[] = ($finished - $started) / 1_000_000;
    foreach ($pairs as [$reader, $writer]) {
        fclose($reader);
        fclose($writer);
    }
    unset($readerTasks);
}

$percentiles = static function (array $samples): array {
    sort($samples, SORT_NUMERIC);
    $last = count($samples) - 1;
    $at = static fn(float $p): float => $samples[(int) ceil($p * count($samples)) - 1];
    return ['p50' => $at(0.50), 'p95' => $at(0.95), 'p99' => $at(0.99), 'min' => $samples[0], 'max' => $samples[$last]];
};

printf("PHP %s | rounds=%d | callbacks/round=%d | streams/round=%d\n", PHP_VERSION, $rounds, $callbackCount, $streamCount);
printf("Timer latency (us): %s\n", json_encode($percentiles($timerLatencies), JSON_THROW_ON_ERROR));
printf("I/O latency (us):   %s\n", json_encode($percentiles($ioLatencies), JSON_THROW_ON_ERROR));
printf("Drain time (ms):    %s\n", json_encode($percentiles($totalTimes), JSON_THROW_ON_ERROR));
