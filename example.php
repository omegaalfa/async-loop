<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Omegaalfa\Loop\Loop;
use function Omegaalfa\Loop\{async, awaitAll, delay, readable, writable, run};

$result = run(static function (): array {
    $completed = [];

    $first = async(static function () use (&$completed): void {
        delay(0.05);
        $completed[] = 'primeira';
    });

    $second = async(static function () use (&$completed): void {
        delay(0.02);
        $completed[] = 'segunda';
    });

    awaitAll($first, $second);

    return $completed;
});

var_export($result);
