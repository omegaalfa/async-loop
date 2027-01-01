# Changelog

All notable changes to this project are documented here.

## [Unreleased]

- Handle interrupted PHP 8.6 poll waits like interrupted `stream_select()`
  calls. Signals now return control to the scheduler without dropping
  watchers or restarting deadlines. Other poll failures still propagate.
