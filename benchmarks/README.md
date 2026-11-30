# Event loop benchmarks

Comparative benchmark suite for Omegaalfa Async Loop, ReactPHP, Revolt, Amp and
`omegaalfa/fiber-event-loop`.

Run a small, fast trend check (3 measured rounds and six representative cases):

```sh
php benchmarks/run.php --profile=quick
```

This writes `benchmarks/results/quick.json` and `quick.md`. The quick profile
is intended for adapter smoke checks and rapid comparisons, not statistically
stable performance rankings. Use `--rounds=N` to change its round count.

Run the complete suite (10 measured rounds, plus one isolated warm-up per case):

```sh
php benchmarks/run.php
```

Select cases with `--scenario=callbacks_1000,io` (or `--scenario=all`) and
choose the measured rounds with `--rounds=10`. `--timeout=30` sets the external
per-process safety timeout in seconds. Output is written to
`benchmarks/results/latest.json` and `benchmarks/results/latest.md`.

For a deployment-style comparison without Xdebug, select implementations and
scenarios explicitly. `--no-xdebug` starts child workers with `php -n` and
loads only `ext-sockets`, so CLI INI settings/extensions are otherwise omitted:

```sh
php benchmarks/run.php --scenario=callbacks_10000,fibers_1000,timers_1000,io,mixed \
  --rounds=10 --implementations=omegaalfa,reactphp,fiber_event_loop \
  --no-xdebug --output=investigation-no-xdebug
```

`io_timeout_200` is a focused Omegaalfa-only microbenchmark for 200 local
read/write operations where readiness wins before a one-second timeout. Run it
with `--implementations=omegaalfa`; it isolates the extra timer insertion and
invalidation cost and is not included in `--scenario=all` because the other
adapters do not expose the same task-level timeout contract.

The I/O path investigation includes comparative `io_200`, `io_1000`, and
`io_5000` cases. They reuse one nonblocking local socket pair and perform the
requested number of sequential read/write handoffs, so the 5,000 case does not
require thousands of simultaneously open descriptors. Run without Xdebug and
with at least ten rounds:

```sh
php benchmarks/run.php --scenario=io_200,io_1000,io_5000 --rounds=10 \
  --implementations=omegaalfa,reactphp,fiber_event_loop \
  --no-xdebug --timeout=60 --output=io-path-comparison
php benchmarks/io_path.php 10
```

`io_path.php` uses a benchmark-only `IoDriver` decorator to time registration,
removal, and `wait()`, plus isolated estimates for warning-handler setup,
`WaitHandle`/`IoEvent` allocation, and stream-array rebuilding. The decorator
adds measurement overhead; the isolated `stream_select()` microbenchmark is
diagnostic rather than a prediction of end-to-end savings. Neither script
changes production code. Outputs are `results/io-path-comparison.*`,
`results/io-path-diagnostics.*`, and `results/io-path-regression.*`.

On PHP 8.6, compare the drivers with persistent loopback TCP connections:

```sh
php benchmarks/poll_driver.php
```

The default cases use 500, 1,000 and 2,000 keep-alive connections; 3% receive a
small payload per cycle. The report includes median/p95 latency and throughput.
Pass sizes explicitly to shorten a run, for example `php benchmarks/poll_driver.php 500`.

The Semaphore backpressure cases are Omegaalfa-only because they exercise its
`Semaphore` API rather than matching third-party primitives. They rapidly
create 1,000 Tasks before draining each 1 ms operation, with no limit and
limits 10/50/100. Run ten isolated rounds with:

```sh
php benchmarks/run.php \
  --scenario=backpressure_unbounded,backpressure_10,backpressure_50,backpressure_100 \
  --rounds=10 --implementations=omegaalfa --no-xdebug --timeout=60 \
  --output=backpressure
```

The report includes submission-to-completion p50/p95/p99, CPU, memory,
throughput, and peak simultaneous operations. Since all Tasks are created
before draining, the limiter does not cap queued Task memory. Interpret lower
throughput alongside reduced active concurrency and queueing latency, not as
an automatic regression. See [SEMAPHORE.md](../docs/SEMAPHORE.md) for the API
contract and backpressure limits.

Compare eager Task-per-item Semaphore with a bounded channel and fixed workers
for 10,000 operations in producer-fast and consumer-fast patterns:

```sh
php benchmarks/channel_comparison.php 10 60
```

Workers run in isolated `php -n` processes with no default PHP memory ceiling,
so the 10,000-Task model reports its actual peak allocation instead of failing
at a machine-specific `memory_limit`. The channel model uses four producers,
100 consumers, capacity 100, and does not create a Task per message. The report
includes CPU, throughput, memory, Task count, maximum queue depth, latency
percentiles, and produced/consumed counts. `results/channel-comparison.json`
contains raw rounds; `results/channel-comparison.md` summarizes them. The two
models have different admission policies, documented in the report and
[BOUNDED_CHANNEL.md](../docs/BOUNDED_CHANNEL.md); interpret latency and throughput
alongside reduced queued Task memory.

Measure Loop observability overhead with ten isolated rounds, no Xdebug, and a
100,000-message bounded-channel load:

```sh
php benchmarks/run.php \
  --scenario=callbacks_10000,fibers_1000,timers_1000,io_200,mixed,channel_100000,stats_callbacks_10000 \
  --rounds=10 --implementations=omegaalfa --no-xdebug --timeout=90 \
  --output=observability-after
```

`stats_callbacks_10000` calls `Loop::getStats()` for every callback; compare it
with `callbacks_10000` to estimate snapshot query cost. For the channel baseline,
extract the pre-change source and set `OMEGAALFA_BENCH_SOURCE_DIR` to its `src`
directory. The five core-scenario baseline is saved in
`results/observability-before.{json,md}`. See
[`../docs/OBSERVABILITY.md`](../docs/OBSERVABILITY.md) for the metrics contract and
interpretation.

Compare the previous `awaitAll()` behavior, the aggregate Task implementation,
and explicit sequential `Task::await()` for 25 concurrent Tasks and 25 local
nonblocking socket-pair requests:

```sh
php benchmarks/await_all_comparison.php 10
```

This runs each strategy in an isolated `php -n` process, warms each case, and
rotates strategy order across rounds. Results include wall time, throughput,
CPU, peak memory, latency percentiles, and Task/Fiber counts in
`results/await-all-comparison.{json,md}`. The request case models local
responses with staggered timers; it is not an external HTTP/network benchmark.

Measure scaling and the extra Task/Fiber cost in top-level and nested Fiber
contexts at 1, 100, 1,000, and 10,000 children:

```sh
php benchmarks/await_all_scale.php 10
```

This runs the legacy helper, current aggregator, and explicit individual awaits
in isolated no-Xdebug workers. The 10,000-Task workers disable PHP's default
memory limit so results reflect available process memory rather than a
machine-specific 128 MiB ceiling. Peak active Tasks are derived from the
workload's known creation schedule; see the report for the derivation.

The fairness and cancellation controls can be run separately with the same
options. `php benchmarks/stages.php 10` measures initialization, registration,
dispatch/wait, and Fiber handoff in isolated workers. Its handoff measurements
include per-operation timestamps and are diagnostic only; do not compare those
numbers directly with the uninstrumented throughput report.
After changing a benchmark adapter, rerun only affected scenarios with
`--merge` to replace those scenario results in the existing `latest` report.

Timer-stage before/after artifacts are `results/timer-baseline.json`,
`results/timer-after.json`, and `results/timer-comparison.md`. Regenerate the
post-change snapshot with `php benchmarks/capture_timer_after.php`, then
render the comparison with `php benchmarks/compare_timer_results.php`.

Each warm-up and measured observation runs in its own PHP process. The parent
process alternates implementation order across rounds, checks the child exit
status and validates the completed/error counts before accepting a result.
Process startup and report writing are outside the measured interval. No
production code or driver settings are changed by this suite.

## Implementations and semantic notes

* **Omegaalfa** uses the public `Task`, `Loop`, and helper APIs in this checkout.
* **ReactPHP** uses `LoopInterface` plus native Fibers suspended on callbacks.
* **Revolt** uses the installed `EventLoop` APIs and native Fibers.
* **Amp** uses `Amp\async`, `Future`, and `Amp\delay`; its scheduler is Revolt.
  The callbacks case uses Revolt's low-level defer because `amphp/amp` has no
  separate callback-queue API. The I/O case uses Revolt stream watchers because
  `amphp/amp` alone does not include an Amp socket/byte-stream package. These
  cases therefore measure Amp orchestration plus the stated Revolt primitive,
  not an Amp-specific I/O implementation.
* **FiberEventLoop** uses the installed `omegaalfa/fiber-event-loop` package's
  `defer`, `async`, `after`, `sleep`, `onReadable`, and `onWritable` APIs. It
  requires PHP 8.2+ and `ext-sockets`. Its `sleep()` internally drives ticks,
  and its Fiber manager resumes suspended Fibers on loop cycles; therefore its
  concurrency/Fiber cases do not have exactly the same suspension policy as
  the other libraries. The I/O case uses its own stream watchers.

The libraries have different contracts for callback priority, timer batching,
and when a newly queued callback becomes eligible. Such policy differences are
part of the measured result and are recorded as limitations; a throughput
ranking is not a claim of drop-in semantic equivalence.

`--profile=full` (the default) retains at least 10 measured rounds. The quick
profile selects `callbacks_10000`, `fibers_1000`, `timers_1000`, `io`,
`concurrency_100`, and `mixed`, with one isolated warm-up per case and
implementation. It does not replace the full suite's round count or coverage.

## Fairness and responsiveness cases

Fairness cases keep callbacks, expired timers, or ready streams continuously
available while recording event latency. The mixed case starts 10,000 callbacks,
1,000 timers, and up to 150 local socket pairs (300 stream resources). Concurrency cases run 100, 500,
and 1,000 asynchronous timer waits. The bounded producer case generates
callbacks faster than a paced consumer for a fixed duration and caps pending
callbacks; it reports the maximum backlog and peak memory. The cap is an
experimental control, not a proposed production backpressure policy.

`timer_cancel_1000` arms 1,000 long-lived asynchronous waits and cancels them
before expiry. Its elapsed time includes invalidation, heap compaction,
cooperative wakeups, and resource cleanup. FiberEventLoop has no matching
task-cancellation contract in the installed API, so its adapter cancels the
equivalent long-lived timer handles and measures each cancellation call. This
is a cleanup-cost comparison rather than an identical API microbenchmark.

The default scenario set also includes callback/Fiber/timer throughput, local
nonblocking socket I/O and a two-second idle wait. Idle CPU figures are process
CPU time over wall time; peak memory is PHP's reported peak allocation. CPU
measurements are process-level and include PHP runtime overhead, but exclude the
parent supervisor.

`hrtime(true)` measures elapsed time. User/system CPU is sampled with
`getrusage()`. Percentiles are computed from individual observed operation
latencies when applicable; rates without per-operation deadlines report total
elapsed latency only. The standard deviation is the sample standard deviation.
Results are machine- and runtime-specific, and should be rerun on each target
deployment platform.

End-to-end timing includes task/callback creation and registration. The public
task APIs of the implementations couple at least some of those steps, so the
suite does not claim a clean creation-versus-scheduler split. The reported
approximate `ns/op` uses end-to-end wall time divided by verified completions.
The mixed case uses 150 local socket pairs (300 stream resources), alongside
10,000 callbacks and 1,000 timers.

The current environment uses PHP CLI under WSL/Linux and the parent CLI has
Xdebug loaded. Ordinary workers inherit that configuration; use `--no-xdebug`
for separate deployment-style measurements. The investigated no-Xdebug results
are stored in `results/investigation-no-xdebug.*` and
`results/investigation-fairness-no-xdebug.*`. Revolt's selected driver and
dependency versions are captured in each report.

`results/candidate-after-no-xdebug.*` records a short-lived experiment that
skipped an empty I/O-driver poll when there were no registered streams. The
production change was reverted because callback throughput showed no
improvement beyond run-to-run variation; the report is kept as the before/after
comparison evidence.
