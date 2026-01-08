<?php


use Omegaalfa\Loop\Co;
use function Async\await;
use function Async\spawn;
use function Async\suspend;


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

echo "Início awaitAll\n";
$start = microtime(true);
$memStart = memory_get_usage(true);
$coroutines = [];
foreach ($urls as $url) {
    $coroutines[] = spawn(function() use ($url) {
        return getUrl($url); // Operação demorada
    });
}

\Async\awaitAll($coroutines);



$end     = microtime(true);
$memEnd  = memory_get_usage(true);
$peakMem = memory_get_peak_usage(true);
echo "\n⏱️ Tempo total Promises: " . round($end - $start, 3) . " s\n";
echo "📦 Memória usada: " . round(($memEnd - $memStart) / 1024, 2) . " KB\n";



echo "Início await\n";
$startr    = microtime(true);
$memStart = memory_get_usage(true);

$coro = spawn(function() use ($urls){
    foreach ($urls as $url) {
        getUrl($url);
    }
});

await($coro); // "Olá, Mundo!"

$end     = microtime(true);
$memEnd  = memory_get_usage(true);
$peakMem = memory_get_peak_usage(true);
echo "\n⏱️ Tempo total Promises: " . round($end - $startr, 3) . " s\n";
echo "📦 Memória usada: " . round(($memEnd - $memStart) / 1024, 2) . " KB\n";

exit();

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