# Semáforo e backpressure de operações

[English](../SEMAPHORE.md) | [Português Brasil](SEMAPHORE.md) | [README em PT-BR](../../README.pt-BR.md)

`Omegaalfa\Loop\Semaphore` limita o número de operações que adquiriram uma vaga.
Construa-o com uma capacidade positiva e execute cada operação assíncrona dentro
de `withPermit()`:

```php
$semaphore = new Omegaalfa\Loop\Semaphore(20);

$task = new Omegaalfa\Loop\Task(static function () use ($semaphore): void {
    $result = $semaphore->withPermit(static function (): mixed {
        // Start/use one bounded operation. Loop waits are cooperative here.
        Omegaalfa\Loop\Loop::get()->sleep(0.01);
        return null;
    });
});
```

Se houver capacidade disponível, a operação entra imediatamente. Caso contrário,
a Task atual suspende cooperativamente em uma fila FIFO ordenada por inserção.
Uma vaga liberada é entregue ao registro de espera ativo mais antigo, e sua Fiber
é retomada pela fila de prontos do Loop; não há polling nem bloqueio de todo o
processo. O cancelamento remove um registro de espera da fila em O(1). O
cancelamento após a aquisição desenrola `withPermit()` e libera a vaga em
`finally`. Exceções também liberam a vaga. Não use a contabilidade privada do
semáforo como substituto de `withPermit()`; a posse manual de permissões não é
exposta intencionalmente. O callback deve cobrir todo o tempo de vida da operação:
se iniciar trabalho que continue de forma assíncrona após retornar, a vaga será
liberada no retorno e não limitará esse trabalho independente.

`close()` é idempotente, impede novas aquisições e entrega
`SemaphoreClosedException` às tarefas ainda na fila. Operações que já possuem
uma vaga podem terminar ou se desenrolar normalmente e liberá-la. Adquirir uma
vaga em um semáforo fechado lança uma exceção imediatamente. Chame `close()` na
limpeza normal da aplicação quando nenhum novo trabalho deva entrar.

Isso limita **operações ativas**, não a criação de Tasks, as filas de callbacks
nem o número de tarefas aguardando capacidade. Criar uma quantidade muito grande
de Tasks ainda consome memória para essas Tasks e suas Fibers suspensas.
Produtores que precisam de memória limitada também devem controlar a criação de
Tasks ou usar uma fila da aplicação com uma política explícita de admissão e
backpressure. O próprio Event Loop não passa a ter um limite global de fila.

Use `getActiveCount()` e `getWaitingCount()` para diagnóstico. O encerramento
cancela cooperativamente Tasks que usam o semáforo; a limpeza de operações ativas
executa por meio de `finally`, enquanto aquisições na fila são removidas com o
WaitHandle de sua Task. Um semáforo não é fechado automaticamente pelo encerramento
do Loop porque pode ser um objeto pertencente à aplicação; o encerramento do Loop
impede que as Tasks canceladas continuem usando o Loop após a limpeza.

## Benchmarks

O benchmark estendido de semáforo é opcional e exige scripts locais de benchmark
que não fazem parte dos arquivos-fonte versionados do pacote. Quando esses scripts
estiverem disponíveis, compare uma rajada de 1.000 operações assíncronas de 1 ms
sem limite e com limites de 10, 50 e 100:

```sh
php benchmarks/run.php \
  --scenario=backpressure_unbounded,backpressure_10,backpressure_50,backpressure_100 \
  --rounds=10 --implementations=omegaalfa --no-xdebug --timeout=60 \
  --output=backpressure
```

O worker cria todas as 1.000 Tasks antes que o Loop as processe até esgotá-las.
Isso modela uma rajada do produtor mais rápida que o consumidor; como a admissão
de Tasks não é limitada, o pico de memória inclui cada Task criada mesmo quando
as operações ativas são limitadas. A latência vai da submissão à conclusão,
portanto execuções limitadas incluem intencionalmente o atraso na fila. Uma vazão
menor é esperada para capacidades menores e, por si só, não é uma regressão: o
limite troca concorrência de pico por um uso mais previsível dos recursos ativos.
Esses casos comparam o limitador da Omegaalfa com seu próprio caminho sem limite;
ReactPHP e Fiber Event Loop não expõem o mesmo contrato de semáforo nesta suíte.
