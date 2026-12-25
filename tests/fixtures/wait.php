<?php

declare(strict_types=1);

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessSupervisor;

// php -n isolates this scripted wait queue from the real Swoole integration tests.
if (class_exists(Swoole\Process::class, false)) {
    exit(77);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$queue = new class {
    public static array $results = [1001, 1002, false, 1004, 1005, 1003];
    public static array $calls = [];
    public static array $signals = [];

    public static function kill(int $pid, int $signal): bool
    {
        self::$signals[] = [$pid, $signal];
        return count(self::$signals) !== 1;
    }

    public static function wait(bool $blocking = true): array|false
    {
        self::$calls[] = $blocking;
        $pid = array_shift(self::$results) ?? throw new RuntimeException('Unexpected extra wait.');
        return $pid === false ? false : ['pid' => $pid, 'code' => 0, 'signal' => 0];
    }
};
class_alias($queue::class, Swoole\Process::class);

// Seed only the parent-side state. No real PID is ever signalled.
$ids = [1003 => 'consumer'];
if ($argv[1] === 'shutdown') {
    // php -n may disable a dynamically loaded pcntl extension.
    if (!defined('SIGTERM')) {
        define('SIGTERM', 15);
    }
    $ids[1006] = 'second';
}
$definitions = $children = [];
foreach ($ids as $pid => $id) {
    $definitions[$id] = new class(new ProcessConfig($id)) extends AbstractProcess {
        protected function run(mixed $arg): void {}
    };
    $children[$id] = ['pid' => $pid, 'intent' => null];
}
$registry = (new ReflectionClass(ProcessRegistry::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($registry, 'processes'))->setValue($registry, $definitions);
$supervisor = new ProcessSupervisor($registry);
foreach ([
    'ownerPid' => getmypid(),
    'children' => $children,
    'keys' => $ids,
] as $property => $value) {
    (new ReflectionProperty($supervisor, $property))->setValue($supervisor, $value);
}

$exits = [];
$supervisor->onProcessExit(static function (AbstractProcess $process, int $pid) use (&$exits): bool {
    $exits[] = $pid;
    return false;
});
if ($argv[1] === 'shutdown') {
    $failure = null;
    try {
        $supervisor->shutdown();
    } catch (RuntimeException $e) {
        $failure = $e->getMessage();
    }
    $first = $queue::$signals;
    $supervisor->shutdown();
    $supervisor->shutdown();
    $queue::$results = [1003, 1006];
    $supervisor->wait(false);
    $supervisor->wait(false);
    echo json_encode([$failure, $first, $queue::$signals, $exits, $supervisor->hasChildren()], JSON_THROW_ON_ERROR);
    return;
}

$rounds = [];
for ($i = 0; $i < 2; ++$i) {
    $queue::$calls = [];
    $result = $supervisor->wait($argv[1] === 'blocking');
    $rounds[] = [$result, $supervisor->hasChildren(), $exits, $queue::$calls];
}
echo json_encode($rounds, JSON_THROW_ON_ERROR);
