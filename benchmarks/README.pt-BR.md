# Benchmarks

[English](README.md) | [Português (Brasil)](README.pt-BR.md)

Os benchmarks versionados incluem `poll_driver.php`, `run.php`, `worker.php` e
`scheduler_fairness.php`. O benchmark de polling compara o backend de polling
com o backend stream-select usando conexões TCP locais em keep-alive.
No PHP 8.6, execute:

```sh
php benchmarks/poll_driver.php
```

O benchmark do scheduler mede a justiça entre callbacks, timers e I/O:

```sh
php benchmarks/scheduler_fairness.php
```

O executor de múltiplas implementações pode ser usado em comparações locais
controladas:

```sh
php benchmarks/run.php --profile=quick --no-xdebug
```

A execução padrão usa 500, 1.000 e 2.000 conexões simultâneas e informa latência
mediana/p95 e operações por segundo. É necessário abrir um listener TCP local;
se o ambiente bloquear `127.0.0.1`, execute em um terminal WSL2 ou do host.

## Reprodução e interpretação

```sh
php benchmarks/poll_driver.php 500 1000 2000 --runs=10 --cycles=200 --scenario=all
```

| Cenário | Trabalho medido |
|---|---|
| `read` | Registros persistentes de leitura; cerca de 3% das conexões recebem payload por ciclo |
| `churn` | A mesma carga, mais registro de escrita, polling e remoção nos streams ativos |

Os sockets são reutilizados entre drivers e execuções, excluindo o estabelecimento
das conexões do intervalo medido. Um aquecimento não cronometrado precede as
medições, e a ordem dos drivers alterna entre execuções. O script emite JSON com
detalhes do PHP/SO, número de execuções, latência em microssegundos e operações
por segundo.

O resultado de `select` pode ficar indisponível acima do limite de descritores
do build. Nesse caso, o erro é informado no lugar de uma taxa de operações;
não cabe uma comparação numérica de ganho nessa escala. `poll_vs_select` só
é emitido quando ambos os drivers concluem. A disponibilidade do driver nativo
depende do build do PHP.

Não se afirma um ranking de desempenho portável. Preserve o JSON gerado com o
ambiente e o comando ao publicar medições. Relatórios locais históricos não
fazem parte da suíte versionada.

Resultados gerados em `benchmarks/results/` são ignorados pelo Git. Relatórios
históricos e dados brutos ficam localmente em `docs/audit/benchmark-results/`,
fora da documentação pública e dos arquivos de release. A documentação pública
da API preserva a interpretação relevante e as limitações da carga.

As dependências dos adaptadores opcionais de terceiros ficam separadas das
dependências de desenvolvimento da raiz. Instale-as apenas para usar scripts
locais de adaptadores não versionados:

```sh
cd benchmarks
composer install
```

O manifesto de benchmark é separado do manifesto do pacote para que usuários
que instalem `omegaalfa/async-loop` não baixem frameworks de benchmark
não relacionados.
