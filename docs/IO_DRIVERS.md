# I/O driver contract

[English](IO_DRIVERS.md) | [Português Brasil](pt-BR/IO_DRIVERS.md)

`IoDriver` isolates stream multiplexing from task scheduling. A driver registers and removes read/write watches by `(streamId, generation)`, waits for readiness or a monotonic timeout, returns `IoEvent` records, and clears its own references. A generation identifies one exact registration, so a late event cannot resume a replacement or canceled `WaitHandle`.

For task-level deadlines on `waitReadable()` and `waitWritable()`, see [I/O wait timeouts](IO_TIMEOUTS.md). Those deadlines use the Loop timer heap; the driver contract does not change.

The driver does not own Fibers, Tasks, cancellation policy, timers, or stream lifetime. The Loop maps returned events to the currently active handle, validates its generation, and alone resumes or throws into the task Fiber. `clear()` and watch removal release driver references but never close caller-owned streams. A future driver can implement `IoDriver` and be selected on first initialization with `Loop::get($driver)`; Task's API does not depend on the selected driver.

On PHP 8.6+, the default `PollDriver` uses the native `Io\Poll` API with a persistent kernel-backed context. It combines read/write waits for the same stream into one watcher. On older PHP versions, or builds without `StreamPollHandle`, the default falls back to `StreamSelectDriver`. Both drivers reject non-stream or already-closed resources at registration, remove closed watches, and deliver `StreamClosedException` at the waiting operation. Poll failures are exposed as `StreamSelectException` for compatibility.

Removing one operation from a shared stream watcher modifies the native interest set and preserves the other operation. A completed, canceled, or timed-out write therefore disables `Write` immediately, avoiding a level-triggered writable busy-loop. If the local stream has already closed, its native watcher is inactive: removal skips native modification but retains the remaining registration until the next wait delivers its `StreamClosedException` exactly once. Stale-generation removals leave current registrations intact.

Peer disconnects are readiness, matching `stream_select()`, rather than driver-level close errors. Native `Error`/`HangUp` allows pending reads and writes to proceed: `fread()` can drain buffered tail data and observe EOF or reset; `fwrite()` reports whether the write succeeds. Readiness does not guarantee a successful transfer. A buffered read may be returned before write readiness, which is checked on a subsequent wait. Only an invalid locally closed resource produces `StreamClosedException` from the driver.

`StreamSelectDriver` remains available for compatibility and comparison. It uses PHP `stream_select()`: other failures throw `StreamSelectException`; recognized interrupted-system-call warnings return no event so the Loop can recompute deadlines. Warnings are captured only around the `stream_select()` call; they are not suppressed globally.

## Driver lifecycle regression test

`tests/DriverLifecycleRegressionTest.php` exercises both backends with deterministic nonblocking socket fixtures. It covers closing a shared stream before removing, canceling, or timing out either direction, preserves the companion close notification, and checks replacement generations and empty nonblocking waits. Disconnect tests compare Poll with Select for buffered tail data, EOF, peer hang-up writability, and TCP reset with and without buffered data. TCP reset fixtures use loopback sockets with `SO_LINGER` and require the sockets extension; native cases are skipped when `Io\Poll` is unavailable.

## Scalability regression test

`tests/PollDriverScalabilityTest.php` models a normal server workload with 600 simultaneous TCP keep-alive connections and one `Task` waiting for input on each connection. This intentionally pushes descriptor numbers beyond the common `FD_SETSIZE=1024` limit. On PHP 8.6, the default `PollDriver` must handle all connections; a `stream_select()` backend commonly fails with `FD_SETSIZE` instead of waiting.

Run it in an environment that allows loopback sockets with:

```sh
vendor/bin/phpunit --no-coverage tests/PollDriverScalabilityTest.php
```

The test is skipped when `Io\\Poll` is unavailable or the environment prohibits opening loopback listeners.

`stream_select()` only accepts stream types supported by the PHP build and platform; wrappers such as zlib may not be selectable. On POSIX, builds can impose an `FD_SETSIZE` limit on descriptor numbers; newer PHP source has changes that grow these sets, so the practical limit depends on the deployed PHP version and build. Windows has additional differences: the PHP manual documents that `proc_open()` pipes fail with `stream_select()`, and console `STDIN` readiness does not guarantee a nonblocking read. See the [PHP manual](https://www.php.net/manual/en/function.stream-select.php). This driver targets moderate descriptor counts and portable socket readiness, not as a replacement for `epoll` or `kqueue`. With no watched streams and a timer deadline, it sleeps until the deadline instead of polling.
