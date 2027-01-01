# Changelog

All notable changes to this project are documented here.

## [Unreleased]

## [1.0.2] - 2027-01-01

- Handle interrupted PHP 8.6 poll waits like interrupted `stream_select()`
  calls. Signals now return control to the scheduler without dropping
  watchers or restarting deadlines. Other poll failures still propagate.
- Harden task cancellation, shutdown cleanup, timer validation, channel
  waiter handling, and I/O lifecycle behavior.
- Add regression coverage for scheduler fairness, timers, semaphores,
  channels, shutdown, I/O drivers, and interrupted polling.
- Update the CI matrix for PHP 8.1–8.6 and align the coding-standard tooling.
- Publish the English and Brazilian Portuguese documentation, security policy,
  contribution guide, and benchmark setup.
- Add reproducible scheduler and multi-implementation benchmark runners.

- Clarify the public API, lifecycle contracts, I/O fallback limits, and
  benchmark methodology.
- Document PHP 8.1–8.6 runtime compatibility and the PHP 8.2+ development
  toolchain requirement.
- Add p99 output to the tracked polling benchmark.
