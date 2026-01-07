<?php

declare(strict_types=1);

namespace Omegaalfa\Loop;

use Fiber;
use Omegaalfa\Loop\traits\StreamManagerTrait;
use Throwable;

class Loop
{
    use StreamManagerTrait;

    /** @var array<string, Fiber> */
    protected array $callables = [];

    /** @var array<string, string> */
    protected array $errors = [];

    /**
     * @var bool
     */
    protected bool $canFork = false;

    /**
     * @var ProcessManager|null
     */
    protected static ?ProcessManager $processManager = null;


    /**
     * @param bool $pntcl
     */
    public function __construct(bool $pntcl = false)
    {
        $this->canFork = function_exists('pcntl_fork');
        if ($this->canFork && !self::$processManager && $pntcl) {
            self::$processManager = new ProcessManager();
        }
    }

    /**
     * @param callable $callable
     * @param float|null $timeout
     * @return string
     */
    public function defer(callable $callable, ?float $timeout = null): string
    {
        $id = uniqid('defer_', true);

        if ($this->canFork && self::$processManager) {
            self::$processManager->defer($id, $callable, $timeout);
        } else {
            $fiber = new Fiber($callable);
            $this->callables[$id] = $fiber;
        }

        return $id;
    }

    /**
     * @param float|int $intervalSeconds
     * @param callable $callback
     * @param int|null $number
     * @return string
     */
    public function repeat(float|int $intervalSeconds, callable $callback, int|null $number = null): string
    {
        $id = uniqid('repeat_', true);
        $fiber = new Fiber(function () use ($intervalSeconds, $callback, $number) {
            $count = 0;
            while (is_null($number) || $count < $number) {
                $this->sleep($intervalSeconds);
                $callback();
                $count++;
            }
        });
        $this->callables[$id] = $fiber;
        return $id;
    }

    /**
     * @param float|int $seconds
     * @param callable $callback
     * @return string
     */
    public function addTimer(float|int $seconds, callable $callback): string
    {
        $id = uniqid('timer_', true);
        $fiber = new Fiber(function () use ($seconds, $callback) {
            $this->sleep($seconds);
            $callback();
        });
        $this->callables[$id] = $fiber;
        return $id;
    }

    /**
     * @param string $id
     * @return void
     */
    public function cancel(string $id): void
    {
        if (isset($this->callables[$id])) {
            unset($this->callables[$id]);
        }

        if ($this->canFork && self::$processManager) {
            self::$processManager->cancel($id);
        }
    }

    /**
     * @return void
     */
    private function execCallables(): void
    {
        foreach ($this->callables as $id => $fiber) {
            try {
                $this->call($id, $fiber);
            } catch (Throwable $exception) {
                $this->errors[$id] = $exception->getMessage();
            }
        }
    }

    /**
     * @param string $id
     * @param Fiber $fiber
     * @return mixed
     * @throws Throwable
     */
    protected function call(string $id, Fiber $fiber): mixed
    {
        if (!$fiber->isStarted()) {
            return $fiber->start($id);
        }

        if (!$fiber->isTerminated()) {
            try {
                return $fiber->resume();
            } catch (Throwable $exception) {
                $this->errors[$id] = $exception->getMessage();
            }
        }

        unset($this->callables[$id]);
        return $fiber->getReturn();
    }

    /**
     * @param float|int $seconds
     * @return void
     * @throws Throwable
     */
    public function sleep(float|int $seconds): void
    {
        $stop = microtime(true) + $seconds;
        while (microtime(true) < $stop) {
            $this->next();
        }
    }

    /**
     * @param mixed|null $value
     * @return mixed
     * @throws Throwable
     */
    public function next(mixed $value = null): mixed
    {
        return Fiber::suspend($value);
    }

    /**
     * @param callable $callback
     * @param float|int $timeout
     * @return string
     */
    public function setTimeout(callable $callback, float|int $timeout): string
    {
        usleep((int)($timeout * 1000000));
        return $this->defer($callback);
    }


    /**
     * @return void
     */
    public function run(): void
    {
        while (self::$processManager?->hasPending()) {
            $this->execCallables();
            if ($this->canFork && self::$processManager) {
                self::$processManager->tick();
                if (!self::$processManager->hasPending()) {
                    break;
                }
            }
        }

        while (!empty($this->callables)) {
            $this->execCallables();
        }
    }

    /**
     * @return array
     */
    public function getErrors(): array
    {
        return array_merge($this->errors, self::$processManager?->getErrors() ?? []);
    }
}
