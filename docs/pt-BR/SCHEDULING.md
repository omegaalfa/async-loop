# Equidade do escalonador

[English](../SCHEDULING.md) | [Português Brasil](SCHEDULING.md) | [README em PT-BR](../../README.pt-BR.md)

Cada tick do Loop processa no máximo 256 callbacks prontos, 256 temporizadores vencidos e 256 eventos de I/O pendentes. Essas quantidades são cotas de atendimento, não capacidades de fila: o trabalho permanece em ordem FIFO na fila de callbacks, em ordem de temporização no heap ou na ordem dos eventos do driver até um tick posterior. Nenhum item é rejeitado por causa de uma cota. Manter cotas separadas permite que callbacks continuamente reabastecidos ou temporizadores sem atraso avancem sem deixar o I/O atrás de um lote inteiro.

Um driver de I/O pode retornar um lote grande de eventos de prontidão. O Loop retém esse lote e verifica a geração do `WaitHandle` ativo de cada evento ao despachá-lo. O cancelamento e o encerramento invalidam handles, portanto eventos obsoletos são descartados. `stop()` deixa eventos pendentes para um `run()` posterior; o encerramento os limpa.

Essas cotas não são backpressure. `defer()`, a criação de tarefas, os temporizadores e os lotes de eventos do driver ainda podem consumir memória sem limite se os produtores superarem a capacidade de atendimento. As aplicações devem controlar a concorrência ou a produção em seus próprios limites; essa mudança não limita nem descarta trabalho silenciosamente. Um único callback ou segmento de Fiber que execute processamento síncrono de CPU ou I/O bloqueante também não pode ser interrompido pelo escalonador cooperativo. Uma pequena comparação local de cotas de 128, 256 e 512 itens mostrou a relação esperada: 128 reduziu a latência mediana em algumas execuções, mas aumentou as caudas do tempo de esgotamento, enquanto 512 piorou a latência de cauda de temporizadores e I/O. A cota independente de 256 produziu o resultado mais equilibrado abaixo; trata-se de uma política de atendimento, não de um limite de capacidade.

`StreamSelectDriver` reconstrói os arrays de leitura/escrita do PHP a partir dos monitoramentos ativos a cada espera, em O(R + W) para R registros de leitura e W de escrita, além dos custos de `stream_select()`. Isso permanece inalterado. Uma verificação local com 600 pares de sockets excedeu o `FD_SETSIZE` dessa compilação do PHP; nenhuma estrutura de dados alternativa foi introduzida porque as medições não isolam a construção dos conjuntos como custo dominante.

## Reprodução

As medições de equidade abaixo foram produzidas com um script local opcional de
benchmark que não faz parte dos arquivos-fonte versionados do pacote. Se estiver
disponível, ele pode ser executado como `php benchmarks/scheduler_fairness.php [rounds] [callbacks-per-round] [streams-per-round]`.
O script registra leitores, enfileira um acúmulo de callbacks, deixa todos os
streams prontos e mede a latência dos callbacks de temporizadores e de I/O na
execução sob carga.

Registrado no PHP 8.5.4 CLI no ambiente WSL atual, com 10.000 callbacks, um stream e 50 rodadas. A comparação usa o mesmo código e ambiente: a primeira execução define cada cota como 100.000 (efetivamente sem cota para essa carga), e a segunda usa 256:

| Métrica | Cotas de 100.000 itens p50 / p95 / p99 | Cotas de 256 itens p50 / p95 / p99 |
| --- | --- | --- |
| Latência do temporizador (us) | 4,983 / 5,451 / 8,515 | 138 / 275 / 285 |
| Latência de I/O (us) | 5,034 / 5,496 / 8,987 | 168 / 335 / 338 |
| Tempo de esgotamento (ms) | 5.09 / 5.55 / 9.08 | 5.19 / 5.71 / 6.68 |

A execução com 300 streams usa 1.000 callbacks por 10 rodadas e mede p50/p95/p99 de I/O de aproximadamente 3.3 / 6.3 / 6.8 ms neste ambiente. Execuções repetidas mostram variação perceptível na cauda no host compartilhado; trate esses valores como observações locais, não como garantias portáveis de desempenho.
