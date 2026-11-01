<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Omegaalfa\Loop\Loop;
use function Omegaalfa\Loop\{async, awaitAll, delay, readable, writable, run};

$loop = Loop::get();
$loop->after(1.0, static function (): void {
    echo "um segundo passou\n";
});
$loop->run();
