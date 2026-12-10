# Cancelamento cooperativo de tarefas

[English](../CANCELLATION.md) | [Português Brasil](CANCELLATION.md) | [README em PT-BR](../../README.pt-BR.md)

`Task::cancel(): bool` solicita o cancelamento. Retorna `true` quando a solicitação é aceita e `false` quando a tarefa já está em um estado terminal ou já tem uma solicitação pendente. Uma tarefa termina no estado `cancelled` quando a exceção de cancelamento escapa de seu callable; um callable pode capturar `TaskCancelled` e terminar normalmente.

Tarefas na fila são marcadas como canceladas sem iniciar sua Fiber. Para uma tarefa suspensa, o loop remove seu temporizador, monitoramento de I/O ou registro de espera pela tarefa aguardada e, em seguida, injeta `TaskCancelled` nesse ponto de suspensão com `Fiber::throw()`. Isso permite executar blocos `finally`. Callbacks obsoletos de temporizador, pausa, I/O e espera são invalidados e não podem retomar essa Fiber novamente. Cancelar uma tarefa que aguarda outra remove apenas essa relação de espera; não cancela a tarefa aguardada.

Se o cancelamento for solicitado enquanto uma Fiber estiver em execução, ele será entregue em seu próximo ponto de suspensão no Loop. Código PHP síncrono não pode ser interrompido. Uma solicitação de cancelamento feita pela própria tarefa segue o mesmo comportamento nesses pontos.

`await()` lança `TaskCancelled` para uma tarefa cancelada. Exceções comuns de tarefas mantêm seu estado `failed` e sua propagação existentes. `stop()` pausa a execução ativa e permite retomá-la; `shutdown()` realiza a limpeza cooperativa terminal descrita em [SHUTDOWN.md](SHUTDOWN.md). O cancelamento não encerra à força código PHP arbitrário nem garante que a limpeza termine se ela bloquear ou esperar para sempre.
