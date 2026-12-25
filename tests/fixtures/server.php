<?php

declare(strict_types=1);

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessReporter;
use Swoole\Atomic;
use Swoole\Server;
use Swoole\Timer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// A dedicated CLI parent keeps the Server's signal handlers out of the test runner.
$titlesSupported = cli_set_process_title('es-parent') && cli_get_process_title() === 'es-parent';
$registry = new ProcessRegistry(64);
$started = new Atomic();
$server = new Server('127.0.0.1', 0, SWOOLE_PROCESS);
$server->set(['worker_num' => 1, 'reactor_num' => 1, 'log_file' => '/dev/null', 'max_wait_time' => 2]);
$server->on('Receive', static function (): void {});
$server->on('WorkerStart', static function (Server $server, int $id) use ($registry, $started): void {
    $worker = $registry->registerCurrent("worker/$id", 'native-worker', 'workers');
    $worker->heartBeat();
    $deadline = microtime(true) + 3;
    Timer::tick(ProcessReporter::HEARTBEAT_INTERVAL_MS, static function (int $timer) use (
        $registry, $server, $worker, $started, $deadline
    ): void {
        $worker->heartBeat();
        $custom = $registry->getProcessInfo('server/0');
        if (($started->get() > 0 && $custom['lastHeartbeatDelayMs'] !== null) || microtime(true) >= $deadline) {
            Timer::clear($timer);
            $worker->shutdown();
            $server->shutdown();
        }
    });
});
$config = (new ProcessConfig('server/0'))->setProcessName('es-custom')->setProcessGroup('service')->setArg($started);
$process = new class($config) extends AbstractProcess {
    protected function run(mixed $arg): void
    {
        $arg->set(cli_get_process_title() === 'es-custom' ? 1 : 2);
    }
};
$process->getSwooleProcess();
$registry->addProcess($process);
$registry->attachToServer($server);
$server->start();
echo json_encode([$started->get(), $registry->getProcessInfoList(), $titlesSupported], JSON_THROW_ON_ERROR), PHP_EOL;
