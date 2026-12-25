<?php

declare(strict_types=1);

use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessReporter;
use Swoole\Atomic;
use Swoole\Coroutine;
use Swoole\Process;
use Swoole\Server;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$registry = new ProcessRegistry(64);
$oldPid = new Atomic();
$server = new Server('127.0.0.1', 0, SWOOLE_PROCESS);
$server->set([
    'worker_num' => 1,
    'reactor_num' => 1,
    'enable_coroutine' => true,
    'reload_async' => true,
    'max_wait_time' => 4,
    'log_file' => '/dev/null',
]);
$server->on('Receive', static function (): void {});
$server->on('WorkerStart', static function (Server $server, int $id) use ($registry, $oldPid): void {
    $key = "worker/$id";
    $worker = $registry->registerCurrent($key, 'worker', 'http');
    $worker->heartBeat();
    $interval = ProcessReporter::HEARTBEAT_INTERVAL_MS / 1000;
    $deadline = hrtime(true) + 3_000_000_000;
    if ($worker->getGeneration() === 1) {
        $oldPid->set(getmypid());
        Coroutine::sleep($interval);
        $worker->heartBeat();
        $original = $registry->getProcessInfo($key);
        if (!$server->reload()) {
            fwrite(STDERR, "Server rejected reload.\n");
            $server->shutdown();
            return;
        }

        // Keep a coroutine in flight until the replacement has published its first sample.
        do {
            Coroutine::sleep(0.01);
            if (hrtime(true) >= $deadline) {
                fwrite(STDERR, "Replacement worker did not report a heartbeat.\n");
                $server->shutdown();
                return;
            }
            $before = $registry->getProcessInfo($key);
        } while ($before['generation'] !== 2 || $before['lastHeartbeatAt'] === null);

        $late = $worker->heartBeat();
        $afterBeat = $registry->getProcessInfo($key);
        $worker->shutdown();
        $after = $registry->getProcessInfo($key);
        echo json_encode([
            'original' => $original,
            'replacement' => $before,
            'lateAccepted' => $late,
            'afterBeat' => $afterBeat,
            'afterShutdown' => $after,
        ], JSON_THROW_ON_ERROR), PHP_EOL;
        return;
    }

    // Leave the first sample unchanged until the previous worker has exited.
    while (Process::kill($oldPid->get(), 0)) {
        if (hrtime(true) >= $deadline) {
            fwrite(STDERR, "Old worker did not exit.\n");
            $server->shutdown();
            return;
        }
        Coroutine::sleep(0.01);
    }
    Coroutine::sleep($interval);
    $accepted = $worker->heartBeat();
    echo json_encode([
        'pid' => getmypid(),
        'accepted' => $accepted,
        'current' => $registry->getProcessInfo($key),
    ], JSON_THROW_ON_ERROR), PHP_EOL;
    $server->shutdown();
});
$server->start();
