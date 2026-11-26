<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\Task;
use function Omegaalfa\Loop\async;

const CONNECTIONS = 1200;
const MESSAGE = 'hello-from-loop';

$server = null;
$clients = [];
$accepted = [];
$loop = Loop::get();
$responses = 0;

try {
    $context = stream_context_create(['socket' => ['backlog' => CONNECTIONS]]);
    $server = stream_socket_server(
        'tcp://127.0.0.1:0',
        $errno,
        $error,
        STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
        $context
    );
    if ($server === false) {
        throw new RuntimeException("Não foi possível iniciar o servidor: {$error} ({$errno}).");
    }
    stream_set_blocking($server, false);

    $address = stream_socket_get_name($server, false);
    if ($address === false) {
        throw new RuntimeException('Não foi possível descobrir o endereço do servidor.');
    }
    echo "Servidor TCP ouvindo em {$address}\n";
    echo 'Abrindo ' . CONNECTIONS . " conexões simultâneas...\n";

    for ($i = 0; $i < CONNECTIONS; $i++) {
        $client = stream_socket_client("tcp://{$address}", $errno, $error, 5);
        if ($client === false) {
            throw new RuntimeException("Falha ao abrir o cliente {$i}: {$error} ({$errno}).");
        }
        stream_set_blocking($client, false);

        $connection = stream_socket_accept($server, 5);
        if ($connection === false) {
            throw new RuntimeException("Falha ao aceitar a conexão {$i}.");
        }
        stream_set_blocking($connection, false);

        $clients[] = $client;
        $accepted[] = $connection;

        if (($i + 1) % 100 === 0 || $i + 1 === CONNECTIONS) {
            echo '  conexões abertas: ' . ($i + 1) . '/' . CONNECTIONS . "\n";
        }
    }
    fclose($server);
    $server = null;

    $serverTasks = [];
    foreach ($accepted as $index => $connection) {
        $serverTasks[] = async(static function () use ($connection, $index): void {
            Loop::get()->waitReadable($connection);
            $message = fread($connection, 1024);
            if ($message !== MESSAGE) {
                throw new RuntimeException("Mensagem inválida recebida na conexão {$index}.");
            }

            Loop::get()->waitWritable($connection);
            $response = 'echo:' . $message;
            if (fwrite($connection, $response) !== strlen($response)) {
                throw new RuntimeException("Falha ao responder na conexão {$index}.");
            }
            fclose($connection);
        });
    }

    $clientTasks = [];
    foreach ($clients as $index => $client) {
        $clientTasks[] = async(static function () use ($client, $index, &$responses, $loop): void {
            Loop::get()->waitWritable($client);
            if (fwrite($client, MESSAGE) !== strlen(MESSAGE)) {
                throw new RuntimeException("Falha ao enviar na conexão {$index}.");
            }

            Loop::get()->waitReadable($client);
            $response = fread($client, 1024);
            if ($response !== 'echo:' . MESSAGE) {
                throw new RuntimeException("Echo inválido na conexão {$index}.");
            }

            fclose($client);
            $responses++;
            if ($responses === CONNECTIONS) {
                echo "Todas as mensagens foram respondidas: {$responses}/" . CONNECTIONS . "\n";
                $loop->stop();
            }
        });
    }

    $started = hrtime(true);
    $loop->run();
    // stop() returns the current run. Drain any final server-side task cleanup.
    if (count(array_filter([...$serverTasks, ...$clientTasks], static fn(Task $task): bool => !$task->isDone())) > 0) {
        $loop->run();
    }
    $elapsedMs = (hrtime(true) - $started) / 1_000_000;

    if ($responses !== CONNECTIONS) {
        throw new RuntimeException("Execução incompleta: {$responses}/" . CONNECTIONS . ' respostas.');
    }
    echo sprintf("SUCESSO: %d conexões, %d mensagens trocadas, %.2f ms\n", CONNECTIONS, $responses * 2, $elapsedMs);
} finally {
    if (is_resource($server)) {
        fclose($server);
    }
    foreach ($accepted as $connection) {
        if (is_resource($connection)) {
            fclose($connection);
        }
    }
    foreach ($clients as $client) {
        if (is_resource($client)) {
            fclose($client);
        }
    }
}
