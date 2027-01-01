# Tempos limite para esperas de I/O

[English](../IO_TIMEOUTS.md) | [Português Brasil](IO_TIMEOUTS.md) | [README em PT-BR](../../README.pt-BR.md)

`Loop::waitReadable()` e `Loop::waitWritable()` aceitam um tempo limite opcional em
segundos:

```php
$task = new Task(static function () use ($socket): string {
    try {
        Loop::get()->waitReadable($socket, 0.25);
    } catch (IoTimeoutException) {
        return 'deadline expired';
    }

    return (string) fread($socket, 4096);
});
```

Omitir o argumento ou passar `null` mantém a espera sem limite existente.
Os tempos limite usam o heap de temporizadores monotônicos `hrtime()` do Loop.
Ao expirar, o tempo limite lança `IoTimeoutException` na operação suspensa; isso
é uma falha comum da tarefa se ela não capturar a exceção.

Zero é válido e significa expiração imediata. Valores negativos, `INF`, `-INF`,
`NAN` e valores finitos fora do intervalo representável pelo temporizador
monotônico lançam `InvalidArgumentException` antes que um monitoramento de I/O
seja registrado. Os valores são em segundos e podem ser inteiros ou floats.

A prontidão de I/O, a expiração e o cancelamento da tarefa competem para desativar
o mesmo `WaitHandle`. A primeira conclusão processada pelo Loop vence. Ela remove
o outro registro antes de retomar a tarefa ou lançar uma exceção nela, de modo que
eventos de I/O obsoletos e temporizadores invalidados não possam retomar a Fiber
uma segunda vez. Se o driver retornar um evento de prontidão no limite do prazo,
o Loop despachará esse evento no ciclo atual; se o callback de expiração já tiver
sido executado, a espera terá expirado. Portanto, a ordem do escalonador determina
a disputa nesse limite, mas a conclusão continua ocorrendo exatamente uma vez.

Cancelar uma espera de I/O com prazo remove tanto seu monitoramento no driver
quanto seu temporizador. O encerramento limpa os callbacks de temporizadores e
os registros de I/O e, em seguida, entrega o cancelamento cooperativo de tarefas
existente. Os streams continuam pertencendo ao chamador e nunca são fechados por
expiração, cancelamento ou encerramento. A limpeza do cancelamento pode registrar
novas esperas de acordo com o contrato de encerramento existente.
