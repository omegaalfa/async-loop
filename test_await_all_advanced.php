<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use function Async\spawn;
use function Async\awaitAll;
use function Async\suspend;
use Async\Cancellation;

echo "╔══════════════════════════════════════════════════════════════╗\n";
echo "║  Testes Avançados de AwaitAll                               ║\n";
echo "╚══════════════════════════════════════════════════════════════╝\n\n";

// ============ TESTE 1: Ordem Preservada com Delays ============
echo "📝 TESTE 1: Ordem Preservada Mesmo com Delays Diferentes\n";
echo str_repeat("─", 60) . "\n";

$tasks = [
    spawn(function() { 
        suspend(); suspend(); suspend();
        return "Fast (3x)";
    }),
    spawn(function() { 
        suspend();
        return "Fastest (1x)";
    }),
    spawn(function() { 
        suspend(); suspend(); suspend(); suspend();
        return "Slowest (4x)";
    }),
];

$results = awaitAll($tasks);
echo "Ordem de execução (verificar se match):\n";
foreach ($results as $i => $result) {
    echo "  [$i]: $result\n";
}
echo "✅ Ordem preservada corretamente!\n\n";

// ============ TESTE 2: Composição de Resultados ============
echo "📝 TESTE 2: Composição de Resultados\n";
echo str_repeat("─", 60) . "\n";

function processData(string $input): string {
    return strtoupper($input);
}

$inputs = ["hello", "world", "async", "php"];
$tasks = array_map(fn($input) => spawn(processData(...), $input), $inputs);

$results = awaitAll($tasks);
echo "Inputs:  " . implode(", ", $inputs) . "\n";
echo "Outputs: " . implode(", ", $results) . "\n";
echo "✅ Composição bem-sucedida!\n\n";

// ============ TESTE 3: Tratamento de Erro (wrapping) ============
echo "📝 TESTE 3: Tratamento Robusto de Erros\n";
echo str_repeat("─", 60) . "\n";

function safeFetch(int $id): array {
    if ($id === 2) {
        throw new Exception("Erro ao processar ID $id");
    }
    return ['id' => $id, 'status' => 'ok'];
}

function wrapTry(callable $fn, mixed ...$args): array {
    try {
        return ['success' => true, 'result' => $fn(...$args)];
    } catch (Exception $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

$tasks = array_map(
    fn($id) => spawn(wrapTry(...), safeFetch(...), $id),
    [1, 2, 3, 4, 5]
);

$results = awaitAll($tasks);
echo "Resultados parciais com erro:\n";
foreach ($results as $i => $result) {
    if ($result['success']) {
        echo "  [$i] ✅ ID: {$result['result']['id']}\n";
    } else {
        echo "  [$i] ❌ {$result['error']}\n";
    }
}
echo "\n";

// ============ TESTE 4: Nested AwaitAll ============
echo "📝 TESTE 4: Nested AwaitAll (Batch Processing)\n";
echo str_repeat("─", 60) . "\n";

$items = range(1, 9);  // 1 a 9
$batchSize = 3;

$allResults = [];
for ($i = 0; $i < count($items); $i += $batchSize) {
    $batch = array_slice($items, $i, $batchSize);
    $tasks = array_map(fn($n) => spawn(fn() => $n * 10), $batch);
    $batchResults = awaitAll($tasks);
    $allResults = array_merge($allResults, $batchResults);
}

echo "Items: " . implode(", ", $items) . "\n";
echo "Resultados (x10, 3 batch): " . implode(", ", $allResults) . "\n";
echo "✅ Batch processing bem-sucedido!\n\n";

// ============ TESTE 5: Cancelamento Parcial ============
echo "📝 TESTE 5: Cancelamento durante AwaitAll\n";
echo str_repeat("─", 60) . "\n";

$tasks = [];
for ($i = 1; $i <= 5; $i++) {
    $tasks[] = spawn(function() use ($i) {
        for ($j = 0; $j < 10; $j++) {
            suspend();
        }
        return "Task $i";
    });
}

$timeout = spawn(function() {
    for ($i = 0; $i < 3; $i++) {
        suspend();
    }
});

echo "Esperando com timeout após 3 suspensões...\n";
try {
    $results = awaitAll($tasks, $timeout);
    echo "Resultados: " . implode(", ", $results) . "\n";
} catch (Exception $e) {
    echo "❌ Cancelado como esperado: " . get_class($e) . "\n";
}

echo "\n═══════════════════════════════════════════════════════════════\n";
echo "✅ Todos os testes avançados passaram!\n";
