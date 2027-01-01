# Contrato do driver de I/O

[English](../IO_DRIVERS.md) | [Português Brasil](IO_DRIVERS.md) | [README em PT-BR](../../README.pt-BR.md)

`IoDriver` isola a multiplexação de streams do escalonamento de tarefas. Um driver registra e remove monitoramentos de leitura/escrita por `(streamId, generation)`, aguarda prontidão ou um tempo limite monotônico, retorna registros `IoEvent` e limpa suas próprias referências. Uma geração identifica um registro exato, de modo que um evento atrasado não possa retomar um `WaitHandle` substituto ou cancelado.

Para prazos no nível da tarefa em `waitReadable()` e `waitWritable()`, veja [Tempos limite para esperas de I/O](IO_TIMEOUTS.md). Esses prazos usam o heap de temporizadores do Loop; o contrato do driver não muda.

O driver não é responsável por Fibers, Tasks, política de cancelamento, temporizadores nem pelo tempo de vida dos streams. O Loop associa os eventos retornados ao handle atualmente ativo, valida sua geração e é o único que retoma a Fiber da tarefa ou lança exceções nela. `clear()` e a remoção de monitoramentos liberam referências do driver, mas nunca fecham streams pertencentes ao chamador. Um driver futuro pode implementar `IoDriver` e ser selecionado na primeira inicialização com `Loop::get($driver)`; a API de Task não depende do driver selecionado.

No PHP 8.6+, o `PollDriver` padrão usa a API nativa `Io\Poll` com um contexto persistente apoiado no kernel. Ele combina esperas de leitura/escrita para o mesmo stream em um único monitoramento. Em versões anteriores do PHP ou compilações sem `StreamPollHandle`, o padrão recorre a `StreamSelectDriver`. Ambos os drivers rejeitam recursos que não sejam streams ou que já estejam fechados no momento do registro, removem monitoramentos fechados e entregam `StreamClosedException` na operação em espera. Falhas de poll são expostas como `StreamSelectException` por compatibilidade.

Remover uma operação de um monitoramento de stream compartilhado modifica o conjunto nativo de interesses e preserva a outra operação. Portanto, uma escrita concluída, cancelada ou com prazo expirado desativa `Write` imediatamente, evitando um loop ocupado de prontidão para escrita com disparo por nível. Se o stream local já foi fechado, seu monitoramento nativo está inativo: a remoção ignora a modificação nativa, mas preserva o registro restante até a próxima espera entregar sua `StreamClosedException` uma única vez. Remoções com gerações antigas preservam os registros atuais.

Desconexões do par remoto indicam prontidão, como em `stream_select()`, em vez de erros de fechamento do driver. Notificações nativas `Error`/`HangUp` permitem prosseguir com leituras e escritas pendentes: `fread()` pode consumir os dados restantes no buffer e observar EOF ou reset; `fwrite()` informa se a escrita teve sucesso. Prontidão não garante uma transferência bem-sucedida. Uma leitura com dados no buffer pode ser retornada antes da prontidão para escrita, verificada em uma espera posterior. Apenas um recurso inválido fechado localmente produz `StreamClosedException` no driver.

`StreamSelectDriver` continua disponível para compatibilidade e comparação. Ele usa `stream_select()` do PHP: outras falhas lançam `StreamSelectException`; avisos reconhecidos de chamada de sistema interrompida não retornam eventos, para que o Loop possa recalcular os prazos. Os avisos são capturados apenas em torno da chamada de `stream_select()`; não são suprimidos globalmente.

## Teste de regressão do ciclo de vida dos drivers

`tests/DriverLifecycleRegressionTest.php` exercita ambos os backends com sockets não bloqueantes determinísticos. Ele cobre o fechamento de um stream compartilhado antes de remover, cancelar ou expirar o prazo de uma das operações, preserva a notificação de fechamento da outra espera e verifica substituições de geração e esperas vazias sem bloqueio. Os testes de desconexão comparam Poll com Select para dados restantes no buffer, EOF, prontidão para escrita após hang-up remoto e reset TCP com e sem dados no buffer. Os cenários de reset TCP usam sockets de loopback com `SO_LINGER` e exigem a extensão sockets; os casos nativos são ignorados quando `Io\Poll` não está disponível.

## Teste de regressão de escalabilidade

`tests/PollDriverScalabilityTest.php` modela uma carga normal de servidor com 600 conexões TCP keep-alive simultâneas e uma `Task` aguardando entrada em cada conexão. Isso eleva intencionalmente os números dos descritores além do limite comum de `FD_SETSIZE=1024`. No PHP 8.6, o `PollDriver` padrão deve lidar com todas as conexões; um backend de `stream_select()` normalmente falha com `FD_SETSIZE` em vez de aguardar.

Execute-o em um ambiente que permita sockets de loopback com:

```sh
vendor/bin/phpunit --no-coverage tests/PollDriverScalabilityTest.php
```

O teste é ignorado quando `Io\\Poll` não está disponível ou quando o ambiente proíbe abrir listeners de loopback.

`stream_select()` aceita apenas tipos de stream suportados pela compilação do PHP e pela plataforma; wrappers como zlib podem não ser selecionáveis. Em POSIX, as compilações podem impor um limite `FD_SETSIZE` aos números dos descritores; versões mais recentes do código-fonte do PHP têm alterações que ampliam esses conjuntos, portanto o limite prático depende da versão e da compilação do PHP implantadas. O Windows apresenta diferenças adicionais: o manual do PHP documenta que pipes de `proc_open()` falham com `stream_select()` e que a prontidão de `STDIN` do console não garante uma leitura não bloqueante. Veja o [manual do PHP](https://www.php.net/manual/en/function.stream-select.php). Este driver se destina a quantidades moderadas de descritores e à prontidão portável de sockets, sem substituir `epoll` ou `kqueue`. Sem streams monitorados e com um prazo de temporizador, ele dorme até o prazo em vez de fazer polling.
