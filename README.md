# 🚀 Loop - Async Coroutine Library for PHP 8.1+

[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://php.net/)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)
[![Performance](https://img.shields.io/badge/performance-137K%20spawns%2Fs-brightgreen.svg)](#performance)

Uma biblioteca leve e ultra-rápida de **corrotinas assincronetas** baseada em PHP Fibers nativos (8.1+). Execute múltiplas operações concorrentes com sintaxe clara e funcional.

> ⚡ **137K coroutines/s** | 🔥 **5.97µs suspend latency** | 🎯 **Zero dependencies** | 📊 **Type-safe with PHPDoc**

## 📋 Índice

- [O que é?](#o-que-é)
- [Características](#características)
- [Instalação](#instalação)
- [Início Rápido](#início-rápido)
- [API Reference](#api-reference)
- [Exemplos Práticos](#exemplos-práticos)
- [Performance](#performance)
- [Troubleshooting](#troubleshooting)
- [Comparação](#comparação)
- [Licença](#licença)

---

## O que é?

**Loop** é uma biblioteca PHP que permite escrever código **assincroneta com sintaxe síncrona**. Ela usa PHP Fibers (introduzido no PHP 8.1) para gerenciar múltiplas corrotinas em um único thread.

### Quando usar?

✅ **Ideal para:**
- Web scraping em paralelo (múltiplas URLs)
- Batch processing (processar muitos itens)
- Task pipelines (encadear operações)
- Processamento paralelo de dados
- Orquestração de tarefas assincronetas

❌ **Não é ideal para:**
- Servidores TCP/HTTP (use FiberEventLoop)
- Operações de I/O bloqueante pura
- CPU-heavy processing sem yield

---

## Características

### ✨ Core Features

| Feature | Status | Descrição |
|---------|--------|-----------|
| Corrotinas puras | ✅ | Spawn/await com Fibers nativos |
| Ultra-rápido | ✅ | 137K spawns/segundo |
| Cancelamento | ✅ | Cancel com exceções customizadas |
| Finally callbacks | ✅ | Executar código ao completar |
| Type-safe | ✅ | Strict types + PHPDoc completo |
| Zero dependências | ✅ | Apenas PHP nativo |
| Suspensão não-bloqueante | ✅ | 5.97µs por suspend |

### 🚀 Performance

```
Benchmark em Intel i7 16GB / PHP 8.2
├─ Spawning:      137,000/s  (1.24ms para 100)
├─ Suspensão:     167,785/s  (5.97µs cada)
├─ Cancelamento:  139,000/s  (0.72ms para 100)
├─ Memória:       0KB extra para 1000 coroutines
└─ Escalabilidade: Linear até 10K+ coroutines
```

---

## Instalação

### Via Composer (Recomendado)

```bash
composer require omegaalfa/loop
```

### Manual

```bash
git clone https://github.com/omegaalfa/loop.git
cd loop
composer install
```

### Verificar Instalação

```php
<?php
require 'vendor/autoload.php';

use function Async\spawn;
use function Async\await;

echo "✅ Loop instalado com sucesso!\n";
echo "PHP Version: " . PHP_VERSION . "\n";
```

---

## Início Rápido

### 1️⃣ Hello World Assincroneta

```php
<?php
require 'vendor/autoload.php';

use function Async\spawn;
use function Async\await;

// Cria uma corrotina
$coroutine = spawn(function() {
    echo "Olá do mundo assincroneta!\n";
    return "✅ Completado";
});

// Aguarda resultado
$result = await($coroutine);
echo "Resultado: $result\n";
```

**Output:**
```
Olá do mundo assincroneta!
Resultado: ✅ Completado
```

### 2️⃣ Múltiplas Corrotinas

```php
<?php
require 'vendor/autoload.php';

use function Async\spawn;
use function Async\await;

$coroutines = [];

for ($i = 1; $i <= 3; $i++) {
    $coroutines[] = spawn(function() use ($i) {
        echo "Corrotina $i começou\n";
        return "Resultado $i";
    });
}

foreach ($coroutines as $coro) {
    $result = await($coro);
    echo "Got: $result\n";
}
```

### 3️⃣ Suspensão e Resumo

```php
<?php
require 'vendor/autoload.php';

use function Async\spawn;
use function Async\await;
use function Async\suspend;

$coro = spawn(function() {
    echo "1️⃣ Iniciando\n";
    suspend();  // Pausa aqui
    echo "2️⃣ Resumido\n";
    suspend();  // Pausa novamente
    echo "3️⃣ Finalizado\n";
    return "Done!";
});

await($coro);
```

---

## API Reference

### Funções Globais

#### `spawn(callable $callable, mixed ...$args): Coroutine`

Cria e enfileira uma nova corrotina para execução.

**Parâmetros:**
- `callable $callable` - Função a executar
- `mixed ...$args` - Argumentos a passar para a função

**Retorno:** `Coroutine` - Objeto para gerenciar a corrotina

**Exemplo:**
```php
$coro = spawn(function(string $name) {
    return "Olá, $name!";
}, "Mundo");

$result = await($coro); // "Olá, Mundo!"
```

---

#### `await(Completable $awaitable, ?Completable $cancellation = null): mixed`

Aguarda uma corrotina completar e retorna seu resultado.

**Parâmetros:**
- `Completable $awaitable` - Corrotina a aguardar
- `?Completable $cancellation` - Corrotina de cancelamento (opcional)

**Retorno:** `mixed` - Resultado da corrotina

**Throws:** 
- `Throwable` - Exceção lançada pela corrotina
- `Cancellation` - Se a corrotina foi cancelada

**Exemplo:**
```php
try {
    $result = await($coro);
    echo "Resultado: $result\n";
} catch (Cancellation $e) {
    echo "Cancelada: " . $e->getMessage() . "\n";
}
```

---

#### `suspend(): void`

Suspende a corrotina atual, permitindo que outras executem.

**Nota:** Só funciona dentro de uma corrotina!

**Exemplo:**
```php
spawn(function() {
    echo "Antes\n";
    suspend();  // Pausa
    echo "Depois\n";
});
```

---

#### `get_coroutines(): array`

Retorna todas as corrotinas criadas (apenas para debug).

**Retorno:** `array` - Array associativo de corrotinas

**Exemplo:**
```php
$coroutines = get_coroutines();
echo "Total de corrotinas: " . count($coroutines) . "\n";
```

---

### Classe: Coroutine

Representa uma corrotina executável.

#### Métodos Principais

| Método | Retorno | Descrição |
|--------|---------|-----------|
| `getId()` | `int` | ID único da corrotina |
| `getResult()` | `mixed` | Resultado (ou null se não completada) |
| `getException()` | `?Throwable` | Exceção (se houver) |
| `isCompleted()` | `bool` | Se completou |
| `isRunning()` | `bool` | Se está rodando |
| `isSuspended()` | `bool` | Se está suspensa |
| `isCancelled()` | `bool` | Se foi cancelada |
| `isCancellationRequested()` | `bool` | Se cancelamento foi solicitado |
| `isStarted()` | `bool` | Se iniciou |
| `isQueued()` | `bool` | Se está enfileirada |

#### `cancel(?Cancellation $cancellation = null): void`

Cancela a corrotina.

**Parâmetros:**
- `?Cancellation $cancellation` - Exceção customizada (opcional)

**Exemplo:**
```php
$coro = spawn(function() {
    try {
        suspend();
    } catch (Cancellation $e) {
        echo "Cancelada: " . $e->getMessage() . "\n";
    }
});

$coro->cancel(new Cancellation("Tempo expirou"));
try {
    await($coro);
} catch (Cancellation $e) {
    echo "Final: " . $e->getMessage() . "\n";
}
```

---

#### `finally(callable $callback): void`

Registra um callback para executar quando a corrotina completar.

**Parâmetros:**
- `callable $callback` - Função com assinatura `function(Coroutine $coro): void`

**Exemplo:**
```php
$coro = spawn(function() {
    return "resultado";
});

$coro->finally(function(Coroutine $c) {
    echo "Corrotina {$c->getId()} completada!\n";
});

await($coro);
// Output: Corrotina 1 completada!
```

---

#### `getSpawnLocation(): string`

Retorna onde a corrotina foi criada (arquivo:linha).

```php
$coro = spawn(function() { return 1; });
echo "Criada em: " . $coro->getSpawnLocation() . "\n";
```

---

#### `getSuspendLocation(): string`

Retorna onde a corrotina foi suspensa (último point de suspend).

---

### Exceções

#### `Cancellation extends Exception`

Lançada quando uma corrotina é cancelada.

```php
try {
    $coro = spawn(function() { /* ... */ });
    $coro->cancel(new Cancellation("Timeout"));
    await($coro);
} catch (Cancellation $e) {
    echo "Cancelada: " . $e->getMessage() . "\n";
}
```

---

## Exemplos Práticos

### 1. Web Scraping Paralelo

```php
<?php
require 'vendor/autoload.php';

use function Async\spawn;
use function Async\await;

$urls = [
    'https://api.github.com/users/omegaalfa',
    'https://api.github.com/users/torvalds',
];

$coroutines = [];
echo "⏳ Buscando dados...\n\n";

foreach ($urls as $url) {
    $coroutines[$url] = spawn(function(string $u) {
        $ctx = stream_context_create([
            'http' => ['timeout' => 10, 'user_agent' => 'Loop/1.0']
        ]);
        
        try {
            $data = @file_get_contents($u, false, $ctx);
            $json = json_decode($data, true);
            return [
                'status' => 'ok',
                'name' => $json['name'] ?? 'Unknown',
                'repos' => $json['public_repos'] ?? 0,
            ];
        } catch (Exception $e) {
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
    }, $url);
}

// Aguarda todas
foreach ($coroutines as $url => $coro) {
    try {
        $result = await($coro);
        if ($result['status'] === 'ok') {
            echo "✅ {$result['name']} - {$result['repos']} repos\n";
        }
    } catch (Exception $e) {
        echo "❌ Erro: {$e->getMessage()}\n";
    }
}
```

### 2. Cancelamento com Timeout

```php
<?php
require 'vendor/autoload.php';

use function Async\spawn;
use function Async\await;
use function Async\suspend;
use Async\Cancellation;

$coro = spawn(function() {
    for ($i = 1; $i <= 10; $i++) {
        echo "Iteração $i\n";
        suspend();
    }
    return "Completo";
});

// Cancela após 2 suspensões
$timeout = spawn(function() use ($coro) {
    $count = 0;
    while (!$coro->isCompleted() && $count < 2) {
        suspend();
        $count++;
    }
    if (!$coro->isCompleted()) {
        $coro->cancel(new Cancellation("Timeout"));
    }
});

try {
    await($timeout);
    await($coro);
} catch (Cancellation $e) {
    echo "Cancelada: {$e->getMessage()}\n";
}
```

### 3. Finally Callbacks

```php
<?php
require 'vendor/autoload.php';

use function Async\spawn;
use function Async\await;

$coro = spawn(function() {
    echo "Executando...\n";
    return "Sucesso";
});

$coro->finally(function($c) {
    echo "Finally: Corrotina {$c->getId()} completada\n";
});

$result = await($coro);
echo "Resultado: $result\n";
```

---

## Performance

### Benchmark Completo

```bash
php benchmark_vs_fiber_event_loop.php
```

### Resultados Típicos

```
📊 TESTE 1: Spawning de Corrotinas
├─ 100 corrotinas: 1.24ms
├─ 500 corrotinas: 2.65ms
└─ 1000 corrotinas: 7.53ms

📊 TESTE 2: Execução com Suspensões
└─ 1000 suspensões: 5.97ms (5.97µs cada)

📊 TESTE 6: Cancelamento
└─ 100 cancelamentos: 0.72ms

📊 TESTE 5: Memória
└─ 1000 corrotinas: 0KB extra
```

---

## Troubleshooting

### ❓ "Call to undefined function Async\spawn()"

**Solução:**
```php
use function Async\spawn;
use function Async\await;
use function Async\suspend;
```

---

### ❓ "Undefined variable" em closures

**Solução:**
```php
// ✅ Correto
spawn(function() use ($i) {
    echo $i;
});
```

---

### ❓ Corrotina não executa

**Solução:**
```php
// ✅ Correto
$coro = spawn(function() { echo "Hi\n"; });
await($coro);  // Agora executa
```

---

## Comparação com FiberEventLoop

| Aspecto | Loop | FiberEventLoop |
|---------|------|---|
| **Foco** | Corrotinas puras | I/O assíncrono |
| **Spawning** | 137K/s 🏆 | N/A |
| **Suspensão** | 167K/s 🏆 | N/A |
| **TCP/HTTP** | ❌ | ✅ 1.5K/s 🏆 |
| **Timers** | ❌ | ✅ 50K/s 🏆 |

**Conclusão:** São complementares! Use Loop para corrotinas, FiberEventLoop para I/O.

---

## Contribuindo

1. Fork o repositório
2. Crie uma branch (`git checkout -b feature/nova-feature`)
3. Commit suas mudanças (`git commit -m 'Add: nova feature'`)
4. Push (`git push origin feature/nova-feature`)
5. Abra um PR

---

## Licença

MIT License - veja [LICENSE](LICENSE)

---

## 📞 Suporte

- 🐛 Issues: [GitHub Issues](https://github.com/omegaalfa/loop/issues)
- �� Docs: [PHP Fibers](https://www.php.net/manual/en/language.fibers.php)

Feito com ❤️ por [OmegaAlfa](https://github.com/omegaalfa)

⭐ Se este projeto foi útil, considere dar uma estrela!

---

## ✨ AwaitAll - Aguardar Múltiplas Corrotinas

### Função: `awaitAll(array $awaitables, ?Completable $cancellation = null): array`

Aguarda múltiplas `Completable` em paralelo e retorna um array com os resultados **mantendo a ordem original**.

**Características:**
- ✅ Aguarda todas as corrotinas simultaneamente
- ✅ Preserva a ordem dos resultados
- ✅ Suporta timeout via cancelamento
- ✅ Propaga exceções de qualquer corrotina
- ✅ Funciona tanto dentro quanto fora de corrotinas

### Exemplos

#### Básico - Múltiplas Corrotinas

```php
<?php
use function Async\spawn;
use function Async\awaitAll;

$coroutines = [
    spawn(function() { return "Resultado 1"; }),
    spawn(function() { return "Resultado 2"; }),
    spawn(function() { return "Resultado 3"; }),
];

$results = awaitAll($coroutines);
// $results = ["Resultado 1", "Resultado 2", "Resultado 3"]
```

#### Preserva Ordem

```php
$tasks = [
    spawn(fn() => 100 * 2),
    spawn(fn() => 200 * 2),
    spawn(fn() => 300 * 2),
];

$results = awaitAll($tasks);
// Ordem garantida: [200, 400, 600]
```

#### Com Timeout

```php
$timeout = spawn(function() {
    suspend();
    suspend();
});

try {
    $results = awaitAll($tasks, $timeout);
} catch (AwaitCancelledException $e) {
    echo "Timeout: " . $e->getMessage();
}
```

#### Array Vazio

```php
$results = awaitAll([]);
// $results = []
```

### Comparação: await vs awaitAll

| Cenário | await | awaitAll |
|---------|-------|----------|
| **Uma corrotina** | ✅ | ✅ |
| **Múltiplas sequencial** | Funciona mas lento | ✅ Paralelo |
| **Múltiplas paralelo** | Complexo | ✅ Simples |
| **Preserva ordem** | N/A | ✅ Sempre |
| **Suporta timeout** | ✅ | ✅ |

### Exemplos Práticos

#### Buscar Dados de Múltiplas APIs

```php
<?php
use function Async\spawn;
use function Async\awaitAll;

function fetchUrl(string $url) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    return curl_exec($ch);
}

$urls = [
    'https://api.github.com/users/torvalds',
    'https://api.github.com/users/gvanrossum',
    'https://api.github.com/users/guido',
];

$results = awaitAll(
    array_map(fn($url) => spawn(fetchUrl(...), $url), $urls)
);

foreach ($results as $i => $data) {
    echo "API {$i}: " . json_decode($data)->name . "\n";
}
```

#### Processamento de Lote

```php
<?php
use function Async\spawn;
use function Async\awaitAll;

function processItem(int $id): string {
    // Simulação de operação lenta
    for ($i = 0; $i < 3; $i++) {
        suspend();
    }
    return "Item $id processado";
}

$ids = range(1, 10);
$tasks = array_map(fn($id) => spawn(processItem(...), $id), $ids);

$results = awaitAll($tasks);
// Todos os 10 itens processados em paralelo
echo "Processados: " . count($results) . " itens\n";
```

---

