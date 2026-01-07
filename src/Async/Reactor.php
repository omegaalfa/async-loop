<?php

declare(strict_types=1);

namespace Async;

use Throwable;

/**
 * O Reactor é responsável por eventos de entrada/saída.
 */
final class Reactor
{
    private array $timers = [];
    private int $nextTimerId = 1;

    public function addTimer(float $delay, callable $callback): string
    {
        $timerId = 'timer_' . ($this->nextTimerId++);
        $triggerTime = microtime(true) + $delay;
        
        $this->timers[$timerId] = [
            'triggerTime' => $triggerTime,
            'callback' => $callback,
            'recurring' => false,
        ];

        return $timerId;
    }

    public function addRecurringTimer(float $interval, callable $callback): string
    {
        $timerId = 'timer_' . ($this->nextTimerId++);
        $triggerTime = microtime(true) + $interval;
        
        $this->timers[$timerId] = [
            'triggerTime' => $triggerTime,
            'callback' => $callback,
            'interval' => $interval,
            'recurring' => true,
        ];

        return $timerId;
    }

    public function cancelTimer(string $timerId): void
    {
        unset($this->timers[$timerId]);
    }

    public function tick(): void
    {
        $now = microtime(true);

        foreach ($this->timers as $timerId => $timer) {
            if ($now >= $timer['triggerTime']) {
                try {
                    call_user_func($timer['callback']);
                } catch (Throwable $e) {
                    error_log("Erro no timer callback: " . $e->getMessage());
                }

                if ($timer['recurring']) {
                    $this->timers[$timerId]['triggerTime'] = $now + $timer['interval'];
                } else {
                    unset($this->timers[$timerId]);
                }
            }
        }

        usleep(1000);
    }

    public function hasWork(): bool
    {
        return !empty($this->timers);
    }

    public function close(): void
    {
        $this->timers = [];
    }
}
