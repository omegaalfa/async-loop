# Benchmarks

[English](README.md) | [Português (Brasil)](README.pt-BR.md)

The tracked benchmark is `poll_driver.php`. It compares the public polling
backend with the stream-select backend using local TCP keep-alive connections.
On PHP 8.6, run:

```sh
php benchmarks/poll_driver.php
```

The default run exercises 500, 1,000 and 2,000 simultaneous connections and
reports median/p95 latency and operations per second. A local TCP listener is
required; if the environment blocks `127.0.0.1`, run it in a normal WSL2 or
host terminal.

## Reproduction and interpretation

```sh
php benchmarks/poll_driver.php 500 1000 2000 --runs=10 --cycles=200 --scenario=all
```

| Scenario | Measured work |
|---|---|
| `read` | Persistent read registrations; approximately 3% of connections receive payload per cycle |
| `churn` | The same workload plus write registration, polling and removal on active streams |

Sockets are reused across drivers and runs, excluding connection setup from
the measured interval. An untimed warm-up precedes measurements, and driver
order alternates between runs. The script emits JSON containing PHP/OS details,
run counts, latency in microseconds and operations per second.

The `select` result may be unavailable above the build's descriptor limit. Its
error is reported instead of a throughput value; it cannot support a numerical
speedup comparison at that size. `poll_vs_select` is emitted only when both
drivers completed. The native driver's availability depends on the PHP build.

No portable performance ranking is claimed here. Preserve the generated JSON
with the environment and command when publishing measurements. Historical
local reports are not part of the versioned benchmark suite.

Generated output in `benchmarks/results/` is ignored by Git. Historical reports
and raw data are retained locally under `docs/audit/benchmark-results/`, outside
the public documentation and release archives. The public API documentation
retains the relevant interpretation and workload limitations.

Optional third-party benchmark adapters are isolated from the library's root
development dependencies. Install them only when using local, untracked
adapter scripts:

```sh
cd benchmarks
composer install
```

The benchmark manifest is intentionally separate from the package manifest so
users installing `omegaalfa/async-loop` do not download unrelated benchmark
frameworks.
