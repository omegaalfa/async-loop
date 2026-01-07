<?php

declare(strict_types=1);

namespace Omegaalfa\Loop;

use Closure;
use Fiber;
use Revolt\EventLoop;
use Throwable;

class Co
{
    private static int $repeat = 0;

    private static string $idRepeat;
    /**
     * @var Loop
     */
    protected Loop $loop;

    protected array $errors = [];

    /**
     * @var Co|null
     */
    protected static ?Co $instance = null;

    /**
     * @param float|int $seconds
     * @return void
     * @throws Throwable
     */
    public static function sleep(float|int $seconds): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            throw new \RuntimeException("sleep() deve ser chamado dentro de uma Fiber");
        }

        EventLoop::delay($seconds, fn() => $fiber->resume());
        Fiber::suspend();
    }


    /**
     * @param callable $callable
     *
     * @return void
     */
    public static function go(callable $callable): void
    {
        $id = uniqid('defer_', true);
        EventLoop::queue(function () use ($callable, $id) {
            $fiber = new Fiber(function () use ($callable, $id) {
                try {
                    $callable();
                } catch (Throwable $e) {
                    $this->errors[$id] = $e->getMessage();
                }
            });
            $fiber->start();
        });
    }


    /**
     * @param float|int $seconds
     * @param callable $callback
     * @return string
     */
    public static function addTimer(float|int $seconds, callable $callback): string
    {
        $id = EventLoop::delay($seconds, function () use ($callback) {
            $fiber = new Fiber($callback);
            $fiber->start();
        });
        return $id;
    }

    /**
     * @param Closure $awaiter
     * @return void
     * @throws Throwable
     */
    public static function await(Closure $awaiter): void
    {
        $fiber = Fiber::getCurrent();
        $awaiter(fn() => $fiber->resume());
        Fiber::suspend();
    }

    /**
     * @param string $id
     * @return void
     */
    public static function cancel(string $id): void
    {
        EventLoop::cancel($id);
    }

    /**
     * @param float|int $intervalSeconds
     * @param callable $callback
     * @param int|null $number
     *
     * @return void
     */
    public static function repeat(float|int $intervalSeconds, callable $callback, int|null $number = null): void
    {
        self::$idRepeat = EventLoop::repeat($intervalSeconds, function () use ($callback, $number) {
            $fiber = new Fiber($callback);
            $fiber->start();
            self::$repeat++;
            if (self::$repeat === $number) {
                self::cancel(self::$idRepeat);
            }
        });
    }

    /**
     * @param Closure[] $tasks
     * @return void
     * @throws Throwable
     */
    public static function waitAll(array $tasks): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            throw new \RuntimeException("waitAll() deve ser chamado dentro de uma Fiber");
        }

        $counter = count($tasks);
        if ($counter === 0) {
            return;
        }

        foreach ($tasks as $task) {
            EventLoop::queue(function () use (&$counter, $task, $fiber) {
                $f = new Fiber(function () use ($task, &$counter, $fiber) {
                    try {
                        $task();
                    } catch (Throwable $e) {
                        error_log("Erro em waitAll: " . $e->getMessage());
                    } finally {
                        $counter--;
                        if ($counter === 0) {
                            $fiber->resume();
                        }
                    }
                });
                $f->start();
            });
        }

        Fiber::suspend(); // suspende até todas as tarefas chamarem resume
    }

    /**
     * @param callable $callable
     * @return void
     * @throws Throwable
     */
    public static function run(callable $callable): void
    {
        $fiber = new Fiber($callable);
        $fiber->start();
        EventLoop::run();
    }
}
