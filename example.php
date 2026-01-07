<?php

use Omegaalfa\Loop\Async;
use Omegaalfa\Loop\Co;
use Omegaalfa\Loop\Loop;

require_once 'vendor/autoload.php';

$urls = [
    'https://httpbin.org/delay/1',
    'https://httpbin.org/delay/1',
    'https://httpbin.org/delay/2',
    'https://jsonplaceholder.typicode.com/posts/1',
    'https://jsonplaceholder.typicode.com/posts/2',
    'https://jsonplaceholder.typicode.com/posts/3',
    'https://jsonplaceholder.typicode.com/posts/4',
];

function getUrl(string $url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_USERAGENT      => 'BenchmarkScript/1.0'
    ]);

    $response = curl_exec($ch);
    if (curl_errno($ch)) {
        new RuntimeException('CURL error: ' . curl_error($ch));
        curl_close($ch);
        return;
    }

    $info = curl_getinfo($ch);
    curl_close($ch);
    echo "URL: $url | Status: {$info['http_code']} \n";
}

echo "Início\n";
$start = microtime(true);
Co::run(function () use ($urls) {


    Co::waitAll([
        fn() => Co::go(function () use ($urls) {
            return getUrl($urls[0]);
        }),
        fn() => Co::go(function () use ($urls) {
            return getUrl($urls[1]);
        }),
        fn() => Co::go(function () use ($urls) {
            return getUrl($urls[2]);
        }),
        fn() => Co::go(function () use ($urls) {
            return getUrl($urls[3]);
        }),
        fn() => Co::go(function () use ($urls) {
            return getUrl($urls[4]);
        }),
        fn() => Co::go(function () use ($urls) {
            return getUrl($urls[5]);
        }),
        fn() => Co::go(function () use ($urls) {
            return getUrl($urls[6]);
        }),
    ]);


});

//foreach ($urls as $url) {
//    getUrl($url);
//}

echo "Todas concluídas\n";
$end = microtime(true);
echo "Total (Omega): " . round($end - $start, 3) . "s\n";


$startr    = microtime(true);
$memStart = memory_get_usage(true);
$loop = new \Omegaalfa\Loop\Loop(true);

foreach ($urls as $url) {
    $promises[] = $loop->defer(function() use ($url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_USERAGENT      => 'BenchmarkScript/1.0'
        ]);

        $response = curl_exec($ch);
        if (curl_errno($ch)) {
            new RuntimeException('CURL error: ' . curl_error($ch));
            curl_close($ch);
            return;
        }

        $info = curl_getinfo($ch);
        curl_close($ch);
        echo "URL: $url | Status: {$info['http_code']} \n";
    });
}

$loop->defer(function () {
    echo "PID: " . getmypid() . " executando tarefa 1\n";
    sleep(1);
});

$loop->defer(function () {
    echo "PID: " . getmypid() . " executando tarefa 2\n";
    sleep(2);
});


$loop->addTimer(1, function () {
    echo "[Timer] Executado após 1s\n";
});

$loop->setTimeout( function () {
    echo "[setTimeout] Executado após 2s\n";
},2);

$loop->repeat(0.5, function () {
    static $count = 0;
    echo "[Repeat] Executando #$count\n";
    $count++;
    if ($count >= 3) {
        echo "[Repeat] Finalizado\n";
    }
}, 3);

$loop->run();
//
//$end     = microtime(true);
//$memEnd  = memory_get_usage(true);
//$peakMem = memory_get_peak_usage(true);
//echo "\n⏱️ Tempo total Promises: " . round($end - $startr, 3) . " s\n";
//echo "📦 Memória usada: " . round(($memEnd - $memStart) / 1024, 2) . " KB\n";
//


function heavyCalculation(): void
{
    $sum = 0;
    for ($i = 1; $i < 1000000; $i++) {
        $sum += sqrt($i) * log($i);
    }
}

//$loop = new Loop();
//
//
$start = microtime(true);
//
//$loop->defer(function () {
//    echo "PID: " . getmypid() . " executando tarefa 2\n";
//    sleep(2);
//});
//$loop->run();

//$start = microtime(true);
//for ($i = 0; $i < 100; $i++) {
//    Async::run(function () use ($i) {
//        echo "Tarefa $i iniciada\n";
//        Async::await(Async::sleep(0.1));
//        heavyCalculation();
//        echo "Tarefa $i finalizada\n";
//    });
//}
//
//
//Revolt\EventLoop::run();




$end = microtime(true);
echo "Total (Omega): " . round($end - $start, 3) . "s\n";