<?php

declare(strict_types=1);

use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\PollDriver;
use Omegaalfa\Loop\Task;
use PHPUnit\Framework\TestCase;

final class PollDriverScalabilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new ReflectionProperty(Loop::class, 'instance'))->setValue(null, null);
    }

    public function testDefaultDriverHandlesMoreDescriptorsThanStreamSelectFdSetSize(): void
    {
        if (!PollDriver::isAvailable()) {
            self::markTestSkipped('PHP 8.6 Io\\Poll is unavailable.');
        }

        $connectionCount = 600;
        [$server, $clients, $accepted] = $this->openTcpConnections($connectionCount);
        $loop = null;

        try {
            $loop = Loop::get();
            $driver = (new ReflectionProperty(Loop::class, 'ioDriver'))->getValue($loop);
            self::assertInstanceOf(PollDriver::class, $driver);

            $tasks = [];
            foreach ($accepted as $stream) {
                $tasks[] = new Task(static function () use ($stream): string {
                    Loop::get()->waitReadable($stream);
                    return (string) fread($stream, 1);
                });
            }
            foreach ($clients as $client) {
                self::assertSame(1, fwrite($client, 'x'));
            }

            $loop->run();

            foreach ($tasks as $task) {
                self::assertSame('x', $task->await());
            }
        } finally {
            $loop?->shutdown();
            foreach ($accepted as $stream) {
                fclose($stream);
            }
            foreach ($clients as $client) {
                fclose($client);
            }
            fclose($server);
        }
    }

    /** @return array{resource, list<resource>, list<resource>} */
    private function openTcpConnections(int $count): array
    {
        $context = stream_context_create(['socket' => ['backlog' => $count]]);
        $server = @stream_socket_server(
            'tcp://127.0.0.1:0',
            $errno,
            $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $context
        );
        if ($server === false) {
            self::markTestSkipped("Loopback listener unavailable ({$errno}): {$error}");
        }

        $address = stream_socket_get_name($server, false);
        self::assertNotFalse($address);
        $clients = [];
        $accepted = [];
        for ($i = 0; $i < $count; $i++) {
            $client = @stream_socket_client("tcp://{$address}", $errno, $error, 2);
            if ($client === false) {
                fclose($server);
                self::markTestSkipped("Loopback client unavailable ({$errno}): {$error}");
            }
            $connection = @stream_socket_accept($server, 2);
            if ($connection === false) {
                fclose($server);
                fclose($client);
                self::markTestSkipped('Timed out accepting a loopback connection.');
            }
            stream_set_blocking($client, false);
            stream_set_blocking($connection, false);
            $clients[] = $client;
            $accepted[] = $connection;
        }

        return [$server, $clients, $accepted];
    }
}
