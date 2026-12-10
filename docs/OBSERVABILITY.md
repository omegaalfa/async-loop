# Loop and primitive statistics

[English](OBSERVABILITY.md) | [Português Brasil](pt-BR/OBSERVABILITY.md)

The diagnostic methods return snapshots made only of scalar values and nested
arrays. They do not return Tasks, Fibers, closures, streams, heap nodes, or
mutable queue storage. After the first `Loop::getStats()` call initializes the
active Task counters, snapshots do not iterate Tasks, queues, or the timer heap.

```php
$loopStats = Loop::get()->getStats();
$semaphoreStats = $semaphore->getStats();
$channelStats = $channel->getStats();
```

`Loop::getStats()` returns:

| Field | Meaning |
|---|---|
| `state` | Current lifecycle state: `active`, `shutting_down`, or `shut_down`. |
| `tasks.active` | Tasks still registered with this Loop. |
| `tasks.by_state.queued/running/suspended` | Current active Task counts, maintained at each state transition. Terminal Tasks are excluded. |
| `callbacks_ready` | Callbacks currently waiting in the ready FIFO. |
| `timers.active` | Live timers. |
| `timers.invalidated` | Invalidated heap nodes not yet removed by extraction or compaction. Their callback closures have already been cleared. |
| `io.read_watches/write_watches` | Current read and write registrations. |
| `io.pending_events` | I/O events returned by the driver but not yet dispatched. |
| `cycles` | Number of scheduler ticks entered since this Loop instance was created. |
| `tasks_completed_total/cancelled_total/failed_total` | Cumulative terminal Task transitions since Loop creation. |
| `ticks` | Total scheduler iterations. |
| `io_waits` | Number of calls to the configured I/O driver. |
| `io_events` | Number of events returned by the I/O driver. |
| `context_switches` | Fiber `start()` and `resume()` transitions. |

`tasks.active` is the sum of the three `by_state` counts. The first stats query
scans the currently registered Tasks once to initialize these state counts;
subsequent queries are O(1), with counts maintained incrementally. If stats are
never queried, per-transition state tracking stays disabled. Terminal totals
are cumulative because retaining or scanning completed Task objects would add
memory or query cost. A timeout that is caught by its Task counts as normal
completion; an uncaught timeout counts as a failed Task. Cooperative shutdown
cancellation counts when the Task reaches its terminal cancelled state, after
its cleanup has run.

`Semaphore::getStats()` returns `capacity`, `operations_active`,
`permits_available`, `waiters`, and `state` (`open` or `closed`). Active
operations include permits already granted to a waiter but not yet consumed;
a closed semaphore reports no available permits.

`BoundedChannel::getStats()` returns `capacity`, `messages_buffered`,
`messages_reserved`, `capacity_occupied`, `capacity_available`, waiting sender
and receiver counts, and `state` (`open` or `closed`). Occupancy is buffered plus
reserved receives. Reserved messages count against capacity but are not in the
buffer depth.

All these values are snapshots; later Loop activity does not mutate an array
already returned. Metrics use existing O(1) structure counts plus scalar
counters updated on Task transitions and scheduler ticks. The Loop does not
sample time per callback, and it allocates no diagnostics objects per tick.
There is a small always-on integer-counter cost for task terminal totals and
Loop cycles; state transition tracking is disabled until the first snapshot.
Calling `getStats()` adds a fixed number of array allocations and O(1) reads
after initialization. It does not
enable tracing or retain resources.

Call `Loop::get()->enableDetailedTelemetry()` to add the optional
`poll_time_ns` field, which accumulates monotonic time spent inside I/O driver
waits. It is disabled by default to avoid extra `hrtime(true)` calls.

## Benchmarking overhead

The extended benchmark harness used for the measurements below is optional and
is not part of the tracked package sources. If you have the local benchmark
scripts available, use ten rounds with Xdebug disabled:

```sh
php benchmarks/run.php \
  --scenario=callbacks_10000,fibers_1000,timers_1000,io_200,mixed,channel_100000,stats_callbacks_10000 \
  --rounds=10 --implementations=omegaalfa --no-xdebug --timeout=90 \
  --output=observability-after
```

`stats_callbacks_10000` calls `getStats()` once per callback; compare it with
`callbacks_10000` to estimate query cost. The channel case sends and receives
100,000 numbered messages with capacity one and four fixed consumers. It
validates message count and checksum; it does not create one Task per message.
For the pre-instrumentation comparison, run the same `channel_100000` scenario
with `OMEGAALFA_BENCH_SOURCE_DIR` pointing at an extracted baseline `src`
directory. Historical benchmark artifacts are local measurement data and are
not required by the package.

These measurements are host- and PHP-build-specific. Small differences should
be judged against the ten-round spread; the stats-callback case intentionally
includes construction of the returned snapshot arrays.
