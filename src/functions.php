<?php

declare(strict_types=1);

namespace Omegaalfa\Loop;

/**
 * Funções auxiliares para criação de tarefas
 */
function async(callable $fn): Task
{
    return new Task($fn);
}

/**
 * @param Task $task
 * @return mixed
 * @throws \Throwable
 */
function await(Task $task): mixed
{
    return $task->await();
}

/**
 * @param Task ...$tasks
 * @return array<array-key, mixed>
 * @throws \Throwable
 */
function awaitAll(Task ...$tasks): array
{
    if ($tasks === []) {
        return [];
    }

    $group = null;
    $outcome = null;
    $awaitingGroup = (object) ['value' => true];
    $group = async(static function () use ($tasks, &$group, &$outcome, &$awaitingGroup): void {
        $results = [];
        $errors = [];

        try {
            foreach ($tasks as $key => $task) {
                try {
                    $results[$key] = $task->await();
                } catch (\Throwable $error) {
                    if ($group?->isCancellationCleanup()) {
                        throw $error;
                    }

                    $errors[$key] = $error;
                }
            }

            $outcome = ['results' => $results, 'errors' => $errors];
        } finally {
            // Break the temporary reference cycle between the Fiber closure and its Task.
            $tasks = [];
            $results = [];
            $errors = [];
            $group = null;
            if (!$awaitingGroup->value) {
                $outcome = null;
            }
        }
    });

    try {
        $group->await();
    } finally {
        $awaitingGroup->value = false;
    }

    $completedOutcome = $outcome;
    $outcome = null;
    if ($completedOutcome === null) {
        throw new \LogicException('The awaitAll aggregate completed without a result.');
    }
    if ($completedOutcome['errors'] !== []) {
        throw reset($completedOutcome['errors']);
    }

    return $completedOutcome['results'];
}

function delay(float $seconds): void
{
    Loop::get()->sleep($seconds);
}

function pause(): void
{
    Loop::get()->pause();
}

/** @param resource $stream */
function readable($stream): void
{
    Loop::get()->waitReadable($stream);
}

/** @param resource $stream */
function writable($stream): void
{
    Loop::get()->waitWritable($stream);
}

function run(callable $main): mixed
{
    return async($main)->await();
}
