# Guia de Migração: Antiga Loop → Nova Async

## Resumo das Mudanças

A lib foi completamente reescrita com uma nova arquitetura moderna de corrotinas baseada em RFC de PHP Async nativo. O foco agora é em um sistema de corrotinas completo com suporte a cancelamento, deadlock detection e shutdown gracioso.

## Estrutura Nova

```
src/
  Cancellation.php              # Exceção raiz (namespace global)
  Async/
    functions.php               # spawn(), await(), suspend(), etc
    Awaitable.php               # Interface para objetos aguardáveis
    Completable.php             # Interface para single-assignment
    Coroutine.php               # Classe principal de corrotina
    Scheduler.php               # Gerenciador de execução
    Reactor.php                 # Gerenciador de eventos/timers
    Exception.php               # Exceção do namespace Async
    Cancellation.php            # Cancellation do namespace Async
    AwaitCancelledException.php # Exceção de timeout
    DeadlockCancellation.php    # Exceção de deadlock
```

## Alterações de API

### Antes (Loop)
```php
use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\Co;

// Criar loop
$loop = new Loop();
$loop->defer(function() { echo "Deferito"; });
$loop->run();

// Ou com Co
Co::go(function() { echo "Goroutine"; });
Co::run(function() { /* ... */ }, EventLoop::run());
```

### Agora (Async)
```php
use function Async\spawn;
use function Async\await;
use function Async\suspend;

// Criar corrotina (automático)
$coroutine = spawn(function() { 
    echo "Corrotina"; 
    return "resultado";
});

// Aguardar resultado
$result = await($coroutine);

// Suspender voluntariamente
suspend();
```

## Funcionalidades Novas

### 1. Corrotinas de Primeira Classe
```php
$coro = spawn(function() {
    return "resultado";
});

// Múltiplos métodos de verificação
$coro->isStarted();
$coro->isRunning();
$coro->isSuspended();
$coro->isCompleted();
$coro->isCancelled();

// Debug
echo $coro->getSpawnLocation();
echo $coro->getSuspendLocation();
```

### 2. Cancelamento Cooperativo
```php
$coro = spawn(function() {
    try {
        suspend();
    } catch (\Cancellation $e) {
        echo "Cancelado: " . $e->getMessage();
        // Cleanup
    }
});

$coro->cancel(new \Cancellation("User cancelled"));
await($coro);
```

### 3. Callbacks Finally
```php
$coro = spawn(function() {
    // operação
});

$coro->finally(function($completedCoro) {
    echo "Corrotina completada: " . $completedCoro->getId();
});
```

### 4. Detecção Automática de Deadlock
```php
$c1 = spawn(function() use (&$c2) {
    await($c2);  // Espera por c2
});

$c2 = spawn(function() use (&$c1) {
    await($c1);  // Espera por c1 - DEADLOCK!
});

// Resultado: DeadlockCancellation exception
```

### 5. Shutdown Gracioso
```php
try {
    spawn(function() {
        throw new \Exception("Erro");
    });
} finally {
    // Todas as corrotinas são canceladas
    // Recursos são liberados
    // Aplicação encerra normalmente
}
```

## Exemplos de Migração

### Loop.defer() → spawn()
```php
// Antes
$id = $loop->defer(function() {
    echo "Executado";
});
$loop->run();

// Depois
spawn(function() {
    echo "Executado";
});
await($lastCoroutine);
```

### Loop.addTimer() → spawn() com sleep
```php
// Antes
$loop->addTimer(2, function() {
    echo "Após 2 segundos";
});

// Depois (requer integração com event loop)
spawn(function() {
    sleep(2);  // ou usleep, etc
    echo "Após 2 segundos";
});
```

### Co.sleep() → suspend()
```php
// Antes
Co::sleep(1);

// Depois
suspend();  // com evento de timer do Reactor
```

### Co.await() → await()
```php
// Antes
Co::await(function($resolve) {
    // operação assíncrona
    $resolve($resultado);
});

// Depois
await(spawn(function() {
    return $resultado;
}));
```

## Incompatibilidades

### 1. Namespace mudou
- `Omegaalfa\Loop` → `Async` (namespace global para funções)
- Classes em `Async\` namespace

### 2. API Classes removidas
- `Loop` class - substituída por `Scheduler`
- `Co` class - substituída por funções globais do namespace `Async`
- `ProcessManager` - não mais incluído nesta versão

### 3. Comportamento mudou
- `Loop::run()` é automático via `await()`
- `EventLoop` (Revolt) é opcional agora
- Corrotinas não são mais IDs de string, são objetos `Coroutine`

## Migração Passo a Passo

### Passo 1: Atualizar Composer
```json
{
  "require": {
    "omegaalfa/async": "^1.0"
  }
}
```

### Passo 2: Remover Código Loop Antigo
Deletar ou comentar código usando `Omegaalfa\Loop\Loop` e `Omegaalfa\Loop\Co`.

### Passo 3: Usar Nova API
```php
use function Async\spawn;
use function Async\await;

$coroutine = spawn(function() {
    // código assíncrono
    return "resultado";
});

$result = await($coroutine);
```

### Passo 4: Adaptar Tratamento de Erros
```php
// Cancellation é uma classe Error, não Exception
try {
    await($coroutine);
} catch (\Exception $e) {
    // não captura Cancellation
}

// Cancelled é capturado automaticamente pela Coroutine
```

### Passo 5: Testar
```bash
composer test
```

## Benefícios da Nova Arquitetura

1. **Padrão Moderno**: Segue propostas de RFC do PHP Async
2. **Sem Dependências Externas**: Funciona com PHP 8.1+ nativo
3. **Tipo-Safe**: Melhor suporte a tipos e IDE
4. **Debug Melhorado**: Stack traces e informações de localização
5. **Cancelamento Seguro**: Mecanismo cooperativo integrado
6. **Detecção de Deadlock**: Automática e com informações úteis
7. **Shutdown Gracioso**: Limpeza automática de recursos

## Suporte e Documentação

- Veja `README_NEW.md` para documentação completa
- Veja `example_simple.php` para exemplos básicos
- Veja `tests/CoroutineTest.php` para testes

## Problemas Comuns

### "Call to undefined function Async\spawn()"
Certifique-se de que `autoload` está configurado em `composer.json`:
```json
"autoload": {
  "psr-4": {"Async\\": "src/Async/"},
  "files": ["src/Cancellation.php", "src/Async/functions.php"]
}
```

### "Cannot throw Cancellation inside catch (\Exception)"
Cancellation estende Error, não Exception. Use:
```php
try {
    await($coro);
} catch (\Cancellation $e) {
    // Cancellation
} catch (\Exception $e) {
    // Exception (não captura Cancellation)
}
```

### Deadlock durante testes
Certifique-se de que todas as corrotinas têm uma conclusão:
```php
// ❌ Deadlock
spawn(function() { suspend(); });

// ✅ OK
spawn(function() {
    suspend();
    return "done";
});
```
