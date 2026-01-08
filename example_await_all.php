<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use function Async\spawn;
use function Async\await;
use function Async\awaitAll;
use function Async\suspend;
use Async\Cancellation;

echo "╔══════════════════════════════════════════════════════════════╗\n";
echo "║  Exemplos de AwaitAll - Aguardar Múltiplas Corrotinas        ║\n";
echo "╚══════════════════════════════════════════════════════════════╝\n\n";

// ============ EXEMPLO 1: AwaitAll Básico ============
echo "📝 EXEMPLO 1: AwaitAll Básico\n";
echo str_repeat("─", 60) . "\n";

$coros = [];
for ($i = 1; $i <= 3; $i++) {
    $coros[] = spawn(function() use ($i) {
        echo "  Corrotina $i iniciada\n";
        suspend();
        echo "  Corrotina $i retomada\n";
        return "Resultado $i";
    });
}

echo "Aguardando todas as corrotinas...\n";
$results = awaitAll($coros);
echo "Resultados: " . implode(", ", $results) . "\n\n";

// ============ EXEMPLO 2: AwaitAll com Operações Diferentes ============
echo "📝 EXEMPLO 2: AwaitAll com Operações Diferentes\n";
echo str_repeat("─", 60) . "\n";

function fetchData(string $name): string
{
    return "Dados de " . strtoupper($name);
}

function calculateSum(int $a, int $b): int
{
    return $a + $b;
}

$tasks = [
    spawn(fetchData(...), "alice"),
    spawn(fetchData(...), "bob"),
    spawn(calculateSum(...), 5, 3),
    spawn(function() { return "Custom: " . time(); }),
];

echo "Aguardando múltiplas operações...\n";
$results = awaitAll($tasks);

foreach ($results as $i => $result) {
    echo "  Resultado $i: $result\n";
}
echo "\n";

// ============ EXEMPLO 3: AwaitAll Preserva Ordem ============
echo "📝 EXEMPLO 3: AwaitAll Preserva Ordem\n";
echo str_repeat("─", 60) . "\n";

$tasks = [];
$values = [100, 200, 300, 400, 500];

foreach ($values as $val) {
    $tasks[] = spawn(function() use ($val) {
        suspend();
        return $val * 2;
    });
}

echo "Spawn: " . count($tasks) . " corrotinas com valores: " . implode(", ", $values) . "\n";
$results = awaitAll($tasks);
echo "Resultados (ordem preservada): " . implode(", ", $results) . "\n";
echo "Esperado: " . implode(", ", array_map(fn($v) => $v * 2, $values)) . "\n\n";

// ============ EXEMPLO 4: AwaitAll com Array Vazio ============
echo "📝 EXEMPLO 4: AwaitAll com Array Vazio\n";
echo str_repeat("─", 60) . "\n";

$results = awaitAll([]);
echo "Resultados de array vazio: " . json_encode($results) . "\n";
echo "Tipo: " . gettype($results) . ", Tamanho: " . count($results) . "\n\n";

// ============ EXEMPLO 5: AwaitAll com Algumas Já Completadas ============
echo "📝 EXEMPLO 5: AwaitAll com Algumas Já Completadas\n";
echo str_repeat("─", 60) . "\n";

$fast = spawn(function() {
    // Completa imediatamente
    return "Rápido";
});

$slow = spawn(function() {
    suspend();
    suspend();
    return "Lento";
});

echo "Aguardando 1 rápida + 1 lenta...\n";
$results = awaitAll([$fast, $slow]);
echo "Resultados: " . implode(", ", $results) . "\n\n";

echo "═══════════════════════════════════════════════════════════════\n";
echo "✅ Todos os exemplos concluídos!\n";
