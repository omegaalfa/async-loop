<?php

declare(strict_types=1);

use Omegaalfa\Loop\Loop;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimerValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
    }

    /** @return array<string, array{float}> */
    public static function invalidTimeouts(): array
    {
        return [
            'infinity' => [INF],
            'nan' => [NAN],
            'negative' => [-1.0],
            'beyond monotonic range' => [1e12],
        ];
    }

    #[DataProvider('invalidTimeouts')]
    public function testAfterRejectsUnrepresentableDelays(float $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);
        Loop::get()->after($seconds, static function (): void {
        });
    }

    public function testAfterStillAcceptsZeroAndFiniteDelays(): void
    {
        $fired = 0;
        Loop::get()->after(0.0, static function () use (&$fired): void {
            $fired++;
        });
        Loop::get()->after(0.01, static function () use (&$fired): void {
            $fired++;
        });
        Loop::get()->run();

        self::assertSame(2, $fired);
    }
}
