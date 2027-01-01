# Encerramento do Event Loop

[English](../SHUTDOWN.md) | [Português Brasil](SHUTDOWN.md) | [README em PT-BR](../../README.pt-BR.md)

O Loop tem três estados de ciclo de vida: `active`, `shutting_down` e `shut_down`.

- `stop()` interrompe a chamada atual de `run()`. O Loop permanece `active`; callbacks na fila, temporizadores, esperas de I/O e tarefas continuam disponíveis para uma chamada posterior de `run()`.
- `shutdown()` faz a transição para `shutting_down`, descarta callbacks de usuário na fila e temporizadores pendentes, remove todos os monitoramentos atuais de leitura/escrita e solicita o cancelamento de todas as tarefas ativas. O Loop processa a entrega dos cancelamentos e a limpeza cooperativa até esgotá-las e, então, passa a `shut_down` quando não resta nenhuma tarefa.
- Um Loop encerrado é terminal. Chamadas repetidas de `shutdown()` são inofensivas; `run()`, a criação de tarefas, `defer()` e chamadas públicas de `after()` são rejeitadas após o início do encerramento.

Quando chamado fora de `run()`, `shutdown()` executa a limpeza de forma síncrona. Quando chamado de uma Fiber de tarefa, de um callback adiado ou de um callback de temporizador, apenas inicia o encerramento; a pilha atual se desenrola normalmente e o `run()` ativo processa a limpeza até esgotá-la. Se chamado de uma Fiber, essa tarefa recebe o cancelamento em seu próximo ponto de suspensão no Loop. Um callback síncrono pode continuar executando após a chamada até retornar ou alcançar um desses pontos.

Tarefas existentes podem usar `sleep()`, `pause()`, `waitReadable()` e `waitWritable()` durante o desenrolamento do cancelamento para que a limpeza assíncrona em `finally` possa terminar. Essas esperas pertencem à limpeza de cancelamento de uma tarefa existente; criar novas tarefas, agendar callbacks/temporizadores públicos ou iniciar esperas de I/O sem relação com essa limpeza é rejeitado. Uma limpeza que suspende aguarda sua fonte de eventos. Se ela nunca ficar pronta, o encerramento poderá permanecer em `shutting_down`; uma Fiber suspensa fora das primitivas do Loop é diagnosticada como sem possibilidade de retomada. Não há interrupção forçada nem limite de tempo. Uma tarefa que captura o cancelamento pode continuar e atrasar o encerramento. Código PHP síncrono bloqueante também não pode ser interrompido.

Exceções lançadas pela limpeza são mantidas como falhas de tarefas. Quando todas as tarefas terminam e o Loop está no estado terminal, `shutdown()` informa uma falha de limpeza ainda não observada; a exceção original fica disponível como exceção anterior e continua disponível na `Task` que falhou.

O encerramento libera as referências do Loop a callbacks de temporizadores e registros de streams. Ele nunca fecha streams fornecidos pelos chamadores. Exceções de limpeza continuam sendo falhas de tarefas e são expostas por `shutdown()` depois que o Loop alcança seu estado terminal. O contrato do driver de I/O e os limites de portabilidade dos streams estão documentados em [IO_DRIVERS.md](IO_DRIVERS.md).
