<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class XdebugSkipRegressionTest extends TestCase
{
    public function testEnvironmentOverrideDoesNotSkipUninstrumentedChecks(): void
    {
        if (!extension_loaded('xdebug') || !function_exists('proc_open')) {
            self::markTestSkipped('Requires Xdebug and subprocess support.');
        }
        $root = dirname(__DIR__);
        $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . 'require ' . var_export(__DIR__ . '/AwaitAllStressTest.php', true) . ';'
            . '$test = new AwaitAllStressTest("testFailedGroupTaskDoesNotKeepChildTasksAlive");'
            . '(new ReflectionMethod($test, "skipWhenXdebugRetainsFiberFrames"))->invoke($test);'
            . 'echo "checks-enabled";';
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'xdebug.mode=develop', '-r', $code],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            $root,
            ['XDEBUG_MODE' => 'off']
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string)$errors);
        self::assertSame('checks-enabled', $output);
    }
}
