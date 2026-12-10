# BoundedChannel

[English](../BOUNDED_CHANNEL.md) | [Português Brasil](BOUNDED_CHANNEL.md) | [README em PT-BR](../../README.pt-BR.md)

`BoundedChannel` transfere valores entre Tasks por meio de um buffer FIFO com
capacidade positiva fixa. Quando o buffer está cheio, `send()` suspende sua Task;
quando está vazio, `receive()` suspende sua Task. Nenhuma das operações faz polling
nem bloqueia o processo PHP.

```php
use Omegaalfa\Loop\BoundedChannel;
use Omegaalfa\Loop\ChannelClosedException;
use function Omegaalfa\Loop\async;
use function Omegaalfa\Loop\awaitAll;

$channel = new BoundedChannel(2);

$producer = async(static function () use ($channel): void {
    foreach (['red', 'green', 'blue'] as $color) {
        $channel->send($color); // waits when two messages are buffered
    }
    $channel->close();
});

$consumer = async(static function () use ($channel): array {
    $values = [];
    try {
        while (true) $values[] = $channel->receive();
    } catch (ChannelClosedException) {
        // Closed and drained: no more values will arrive.
    }
    return $values;
});

[$unused, $colors] = awaitAll($producer, $consumer);
```

Em programas reais, adicione o autoloader do Composer e importe as APIs necessárias
ao exemplo. O trecho mostra um produtor e um consumidor; qualquer quantidade de
Tasks pode chamar o mesmo canal.

## Contrato das operações

- `new BoundedChannel(int $capacity)` exige `capacity >= 1`.
- `send(mixed $value): void` retorna assim que o valor é aceito no buffer ou
  reservado para um receptor em espera. Se não houver capacidade disponível,
  a Task chamadora suspende em ordem FIFO.
- `receive(): mixed` retorna o valor aceito mais antigo. Se o buffer estiver vazio,
  a Task chamadora suspende em ordem FIFO.
- `close(): void` é idempotente e impede envios futuros.
- Valores já aceitos são preservados. Os consumidores podem esgotá-los após
  `close()`; quando o canal está fechado e vazio, `receive()` lança
  `ChannelClosedException`.
- Produtores ainda bloqueados quando `close()` ocorre recebem
  `ChannelClosedException`; seus valores não aceitos são descartados.
- Um envio é confirmado em seu ponto de aceitação/reserva. Se o cancelamento
  chegar após esse ponto, mas antes que `send()` retorne à sua Fiber, a mensagem
  permanece aceita, embora a Task produtora possa observar `TaskCancelled`.
- Uma recepção reserva exatamente uma mensagem para um consumidor. Se essa Task
  for cancelada após a reserva, mas antes da retomada, a mensagem será devolvida
  ao início do buffer para o próximo receptor.

## Linearização e cancelamento

Cada operação tem um ponto síncrono de confirmação dentro do Event Loop; Fibers
do PHP não executam simultaneamente em várias threads, mas callbacks na fila
ainda podem fazer o cancelamento ou o fechamento ocorrer antes de um callback
de despertar reservado.

- `send()` se lineariza quando seu valor é adicionado ao buffer ou atribuído a um
  receptor em espera. Um remetente bloqueado é aceito quando `pump()` realiza essa
  mesma transferência. Antes desse ponto, o cancelamento remove o registro de
  espera e limpa seu valor. Depois dele, o cancelamento afeta a Task produtora,
  mas não pode retirar a mensagem aceita.
- Um `receive()` direto se lineariza quando remove o primeiro elemento do buffer.
  Para um receptor suspenso, a atribuição ao seu registro de espera é uma reserva;
  a entrega se lineariza quando o Loop consome essa reserva ativa imediatamente
  antes de retomar a Fiber. O cancelamento antes disso devolve o valor ao início
  do buffer. Um despertar obsoleto na fila encontra um WaitHandle inativo e nada faz.
- `close()` se lineariza quando o indicador de fechamento é definido. Ele rejeita
  todos os remetentes ainda na fila e, em seguida, entrega os valores do buffer
  aos receptores em espera antes de sinalizar falha aos receptores restantes sem
  valores. Reservas de recepção existentes e mensagens do buffer já aceitas
  permanecem confirmadas. Repetir `close()` não tem efeito. Um receptor ainda na
  fila quando `close()` o alcança recebe uma falha se o buffer estiver vazio nesse
  momento; se outro receptor for cancelado depois e restaurar um valor reservado,
  uma nova recepção poderá retirar esse valor do canal fechado.

A invariante de capacidade é `mensagens no buffer + recepções reservadas <= capacidade`.
Um remetente aceito é representado por uma mensagem no buffer ou por uma reserva
de receptor, portanto um remetente aguardando seu callback de despertar não cria
uma segunda cópia nem consome capacidade extra. Os contadores públicos de
profundidade informam apenas valores no buffer; eles excluem intencionalmente
as recepções reservadas.

A ordem das mensagens segue a ordem de aceitação. As filas de espera de produtores
e consumidores selecionam, cada uma, o registro de espera ativo mais antigo.
O cancelamento remove esse registro sem reordenar os restantes. Se um receptor
com reserva for cancelado, seu valor volta ao início, preservando a ordem entre
os valores ainda disponíveis; porém, outro receptor pode já ter recebido um valor
posterior antes que essa restauração seja processada. Essa é a exceção documentada
à ordem observável de entrega sob cancelamento.

`TaskCancelled` e `ChannelClosedException` são distintos: o cancelamento pertence
à Task chamadora, enquanto o fechamento do canal é um resultado no nível da
aplicação. Capture cada um no ponto em que a aplicação possa decidir o que fazer.

```php
use Omegaalfa\Loop\ChannelClosedException;
use Omegaalfa\Loop\TaskCancelled;
use function Omegaalfa\Loop\async;

$consumer = async(static function () use ($channel): void {
    try {
        $value = $channel->receive();
        process($value);
    } catch (ChannelClosedException) {
        // Normal end of input.
    } catch (TaskCancelled) {
        // This consumer was canceled; release its own resources in finally.
        throw new TaskCancelled('consumer stopped');
    }
});
```

## FIFO, capacidade e backpressure

O canal preserva a ordem das mensagens e atende separadamente produtores e
consumidores bloqueados em ordem FIFO. Um novo chamador não pode passar à frente
de chamadores já aguardando na fila correspondente. O Loop escalona as Tasks
retomadas por sua fila normal de prontos, portanto a transferência pelo canal
não executa recursivamente outra Fiber dentro de `send()` ou `receive()`.

A capacidade limita as mensagens no buffer mais as temporariamente reservadas.
Uma mensagem reservada conta para a capacidade até que o receptor retome ou que
o cancelamento a devolva ao buffer. `getQueueDepth()` e `getPeakQueueDepth()`
informam mensagens no buffer; transferências reservadas não são contadas nessas
métricas do buffer.

O backpressure atua sobre os produtores em `send()`: eles param de avançar até que
o canal aceite seu valor. Isso não limita automaticamente quantas Tasks produtoras
já foram criadas. Milhares de Tasks podem estar suspensas aguardando envio e ainda
consumir memória. Para limitar também a memória das Tasks, mantenha uma quantidade
fixa de Tasks produtoras/consumidoras e troque valores pelo canal em vez de criar
uma Task por valor.

## Fechamento e encerramento do Loop

`close()` não encerra o Event Loop. Ele desperta operações bloqueadas com
`ChannelClosedException` pela fila de prontos. O fechamento não descarta valores
já presentes no buffer.

O `shutdown()` do Loop cancela cooperativamente Tasks bloqueadas no canal e
remove seus WaitHandles. Uma reserva de recepção cancelada antes da retomada é
restaurada, e um envio cancelado antes da aceitação é removido. Mensagens aceitas
continuam pertencendo ao canal; o encerramento do Loop não fecha o canal nem
destrói valores pertencentes à aplicação. Chame `close()` quando a aplicação
quiser parar os produtores e sinalizar o fim do fluxo.

Nenhuma operação pode interromper à força código PHP síncrono bloqueante.
Callbacks de produtores ou consumidores devem usar esperas cooperativas do Loop
e não devem manter uma reserva de mensagem enquanto realizam trabalho sem
relação com ela e sem limite.

## Diagnóstico

```php
$channel->capacity;            // configured positive integer
$channel->getQueueDepth();     // currently buffered values
$channel->getPeakQueueDepth(); // maximum buffered values observed
$channel->getWaitingSenders();
$channel->getWaitingReceivers();
$channel->isClosed();
```

Essas contagens descrevem o estado do canal, não o número total de Tasks no
processo. Uma fila de remetentes bloqueados pode ser grande mesmo que o buffer
de mensagens nunca exceda sua capacidade configurada.

## Benchmark

Uma comparação estendida pode usar 10.000 itens, capacidade 100, quatro Tasks
produtoras e 100 Tasks consumidoras fixas para comparar o modelo de Semaphore que
cria antecipadamente uma Task por item com o modelo de BoundedChannel com
produtores/consumidores fixos. O relatório de benchmark gerado contém dados de
medição locais e não está incluído no pacote; a documentação de benchmark
versionada cobre o benchmark público de polling.
