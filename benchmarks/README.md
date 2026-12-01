# Benchmarks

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
