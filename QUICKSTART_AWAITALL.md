# ⚡ Quick Start: awaitAll()

## O Básico

```php
<?php
use function Async\spawn;
use function Async\awaitAll;

// Criar múltiplas corrotinas
$tasks = [
    spawn(fn() => "Resultado 1"),
    spawn(fn() => "Resultado 2"),
    spawn(fn() => "Resultado 3"),
];

// Aguardar todas em paralelo
$results = awaitAll($tasks);

// $results = ["Resultado 1", "Resultado 2", "Resultado 3"]
```

## Com Funções

```php
function processUser(int $id): array {
    return ['id' => $id, 'name' => "User $id"];
}

$results = awaitAll(
    array_map(fn($id) => spawn(processUser(...), $id), [1, 2, 3])
);

// Resultado:
// [
//   ['id' => 1, 'name' => "User 1"],
//   ['id' => 2, 'name' => "User 2"],
//   ['id' => 3, 'name' => "User 3"],
// ]
```

## Com Timeout

```php
$timeout = spawn(function() {
    for ($i = 0; $i < 5; $i++) {
        suspend();
    }
});

try {
    $results = awaitAll($tasks, $timeout);
} catch (AwaitCancelledException $e) {
    echo "Timeout!";
}
```

## Com Tratamento de Erro

```php
function safeFetch(int $id): array {
    try {
        return ['id' => $id, 'status' => 'ok'];
    } catch (Exception $e) {
        return ['id' => $id, 'error' => $e->getMessage()];
    }
}

$results = awaitAll(
    array_map(fn($id) => spawn(safeFetch(...), $id), [1, 2, 3])
);
```

## Casos Reais

### 1. Buscar Dados de Múltiplas APIs

```php
$results = awaitAll([
    spawn(fetchGithub(...), "torvalds"),
    spawn(fetchGithub(...), "gvanrossum"),
    spawn(fetchGithub(...), "brendaneich"),
]);

// Todos os 3 buscados em paralelo
foreach ($results as $user) {
    echo $user['name'] . "\n";
}
```

### 2. Processar Array em Lotes

```php
$items = range(1, 100);
$results = [];
$batchSize = 10;

for ($i = 0; $i < count($items); $i += $batchSize) {
    $batch = array_slice($items, $i, $batchSize);
    $batchResults = awaitAll(
        array_map(fn($item) => spawn(processItem(...), $item), $batch)
    );
    $results = array_merge($results, $batchResults);
}
```

### 3. Agregação de Dados

```php
$data = awaitAll([
    spawn(getWeather(...), "São Paulo"),
    spawn(getNews(...), "BBC"),
    spawn(getStocks(...), "PETR4"),
]);

[$weather, $news, $stocks] = $data;
```

## Performance

```
Sequential (await):     150ms para 100 corrotinas
Parallel (awaitAll):    50ms para 100 corrotinas
                        ⚡ 3x mais rápido!
```

## Características-Chave

✅ **Paralelo**: Todas corrotinas rodando simultaneamente
✅ **Ordem Preservada**: Resultados na ordem original
✅ **Timeout**: Suporte a cancelamento
✅ **Erros**: Exceções propagadas corretamente
✅ **Simples**: Uma linha de código

## Importar

```php
use function Async\spawn;
use function Async\awaitAll;
use function Async\suspend;
use Async\Cancellation;
use Async\AwaitCancelledException;
```

## Quando Usar

| Caso | Use |
|------|-----|
| Uma corrotina | `await()` |
| Múltiplas sequencial | `await()` em loop |
| Múltiplas paralelo | ✅ `awaitAll()` |
| Quer primeira que terminar | Crie `awaitAny()` |

## Mais Informações

- **AWAITALL_GUIDE.md**: Guia completo
- **AWAITALL_IMPLEMENTATION.md**: Detalhes técnicos
- **example_await_all.php**: Exemplos funcionais
- **test_await_all_advanced.php**: Testes avançados

---

**Pronto para usar! Teste agora:** `php example_await_all.php`
