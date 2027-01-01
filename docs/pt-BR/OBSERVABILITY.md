# Estatísticas do Loop e das primitivas

[English](../OBSERVABILITY.md) | [Português Brasil](OBSERVABILITY.md) | [README em PT-BR](../../README.pt-BR.md)

Os métodos de diagnóstico retornam snapshots compostos apenas por valores
escalares e arrays aninhados. Eles não retornam Tasks, Fibers, closures, streams,
nós do heap nem armazenamento mutável de filas. Após a primeira chamada de
`Loop::getStats()` inicializar os contadores de Tasks ativas, os snapshots não
percorrem Tasks, filas nem o heap de temporizadores.

```php
$loopStats = Loop::get()->getStats();
$semaphoreStats = $semaphore->getStats();
$channelStats = $channel->getStats();
```

`Loop::getStats()` retorna:

| Campo | Significado |
|---|---|
| `state` | Estado atual do ciclo de vida: `active`, `shutting_down` ou `shut_down`. |
| `tasks.active` | Tasks ainda registradas neste Loop. |
| `tasks.by_state.queued/running/suspended` | Contagens atuais de Tasks ativas, mantidas a cada transição de estado. Tasks em estado terminal são excluídas. |
| `callbacks_ready` | Callbacks atualmente aguardando na fila FIFO de prontos. |
| `timers.active` | Temporizadores ativos. |
| `timers.invalidated` | Nós invalidados do heap ainda não removidos por extração ou compactação. Suas closures de callback já foram limpas. |
| `io.read_watches/write_watches` | Registros atuais de leitura e escrita. |
| `io.pending_events` | Eventos de I/O retornados pelo driver, mas ainda não despachados. |
| `cycles` | Número de ticks do escalonador iniciados desde a criação desta instância do Loop. |
| `tasks_completed_total/cancelled_total/failed_total` | Transições terminais acumuladas de Tasks desde a criação do Loop. |
| `ticks` | Total de iterações do escalonador. |
| `io_waits` | Número de chamadas ao driver de I/O configurado. |
| `io_events` | Número de eventos retornados pelo driver de I/O. |
| `context_switches` | Transições `start()` e `resume()` de Fibers. |

`tasks.active` é a soma das três contagens de `by_state`. A primeira consulta de
estatísticas percorre uma vez as Tasks atualmente registradas para inicializar
essas contagens de estado; consultas posteriores são O(1), com contagens mantidas
incrementalmente. Se as estatísticas nunca forem consultadas, o acompanhamento de
estado por transição permanece desativado. Os totais terminais são cumulativos,
pois reter ou percorrer objetos Task concluídos acrescentaria custo de memória
ou de consulta. Um tempo limite capturado por sua Task conta como conclusão
normal; um tempo limite não capturado conta como falha da Task. O cancelamento
cooperativo no encerramento é contado quando a Task alcança seu estado terminal
cancelado, após a execução de sua limpeza.

`Semaphore::getStats()` retorna `capacity`, `operations_active`,
`permits_available`, `waiters` e `state` (`open` ou `closed`). Operações ativas
incluem permissões já concedidas a um registro de espera, mas ainda não
consumidas; um semáforo fechado não informa permissões disponíveis.

`BoundedChannel::getStats()` retorna `capacity`, `messages_buffered`,
`messages_reserved`, `capacity_occupied`, `capacity_available`, contagens de
remetentes e receptores em espera e `state` (`open` ou `closed`). A ocupação é a
soma das mensagens no buffer e das recepções reservadas. Mensagens reservadas
contam para a capacidade, mas não para a profundidade do buffer.

Todos esses valores são snapshots; atividades posteriores do Loop não alteram
um array já retornado. As métricas usam contagens O(1) de estruturas existentes
mais contadores escalares atualizados nas transições de Tasks e nos ticks do
escalonador. O Loop não mede o tempo de cada callback e não aloca objetos de
diagnóstico por tick. Há um pequeno custo permanente de contadores inteiros para
os totais terminais de tarefas e os ciclos do Loop; o acompanhamento de transições
de estado fica desativado até o primeiro snapshot. Chamar `getStats()` acrescenta
uma quantidade fixa de alocações de arrays e leituras O(1) após a inicialização.
Isso não habilita rastreamento nem retém recursos.

Chame `Loop::get()->enableDetailedTelemetry()` para adicionar o campo opcional
`poll_time_ns`, que acumula o tempo monotônico gasto dentro das esperas do driver
de I/O. Ele fica desativado por padrão para evitar chamadas extras de `hrtime(true)`.

## Medição do custo adicional

A estrutura estendida de benchmark usada nas medições abaixo é opcional e não
faz parte dos arquivos-fonte versionados do pacote. Se você tiver os scripts
locais de benchmark disponíveis, use dez rodadas com o Xdebug desativado:

```sh
php benchmarks/run.php \
  --scenario=callbacks_10000,fibers_1000,timers_1000,io_200,mixed,channel_100000,stats_callbacks_10000 \
  --rounds=10 --implementations=omegaalfa --no-xdebug --timeout=90 \
  --output=observability-after
```

`stats_callbacks_10000` chama `getStats()` uma vez por callback; compare-o com
`callbacks_10000` para estimar o custo de consulta. O caso do canal envia e recebe
100.000 mensagens numeradas com capacidade um e quatro consumidores fixos. Ele
valida a contagem de mensagens e o checksum; não cria uma Task por mensagem.
Para a comparação anterior à instrumentação, execute o mesmo cenário
`channel_100000` com `OMEGAALFA_BENCH_SOURCE_DIR` apontando para um diretório `src`
extraído da versão de referência. Artefatos históricos de benchmark são dados de
medição locais e não são exigidos pelo pacote.

Essas medições são específicas do host e da compilação do PHP. Diferenças pequenas
devem ser avaliadas em relação à dispersão das dez rodadas; o caso com consulta de
estatísticas por callback inclui intencionalmente a construção dos arrays de
snapshot retornados.
