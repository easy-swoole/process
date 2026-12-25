<?php

declare(strict_types=1);

namespace EasySwoole\Process\Tests;

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\Exception\ProcessException;
use EasySwoole\Process\Internal\ProcessSource;
use EasySwoole\Process\PipeType;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessReporter;
use EasySwoole\Process\ProcessSupervisor;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Atomic;
use Swoole\Event;
use Swoole\Process;
use Swoole\Table;
use Swoole\Timer;
use Throwable;

final class LifecycleTest extends ProcessTestCase
{
    public function testIdleProcessesStayAliveUntilShutdown(): void
    {
        $r = new ProcessRegistry();
        $closed = new Atomic();
        $ready = new Atomic();
        foreach ([true, false] as $co) {
            $config = $this->config((string) (int) $co)->setArg([$r, $ready, $closed])->setEnableCoroutine($co);
            $p = new class($config) extends AbstractProcess {
                protected function run(mixed $arg): void
                {
                    [$r, $ready] = $arg;
                    $row = $r->getProcessInfo($this->getConfig()->getProcessId());
                    if ($row['lastHeartbeatAt'] !== null && $row['lastHeartbeatDelayMs'] === null) {
                        $ready->add();
                    }
                }

                protected function onShutDown(): void
                {
                    $this->getConfig()->getArg()[2]->add();
                }
            };
            $p->getSwooleProcess();
            $r->addProcess($p);
        }
        $s = new ProcessSupervisor($r);
        $s->start();
        try {
            $this->eventually(fn() => $ready->get() === 2);
            $this->eventually(fn() => count(array_filter(
                $r->getProcessInfoList(),
                static fn($row) => $row['lastHeartbeatDelayMs'] !== null
            )) === 2);
            self::assertFalse($s->wait(false));
            $s->shutdown();
            $this->eventually(function () use ($s): bool {
                while ($s->wait(false)) {
                }
                return !$s->hasChildren();
            });
            self::assertSame(2, $closed->get());
            foreach ($r->getProcessInfoList() as $row) {
                self::assertSame(ProcessSource::CUSTOM->value, $this->rawTable($r)->get($row['processId'], 'source'));
                self::assertSame(1, $row['generation']);
                self::assertNotNull($row['shutdownAt']);
            }
        } finally {
            $this->finish($s);
        }
    }

    public function testManagedEntryResetsInheritedPeakBeforeFirstHeartbeatOnEachStart(): void
    {
        $registry = new ProcessRegistry(32);
        $process = new class($this->config('managed')) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                Timer::clearAll(); // Keep only the first heartbeat for this generation.
            }
        };
        $supervisor = new ProcessSupervisor($registry->addProcess($process));
        $buffer = str_repeat('x', 8 * 1024 * 1024);
        unset($buffer);
        $parentPeak = memory_get_peak_usage(true);

        try {
            $supervisor->start();
            foreach ([1, 2] as $generation) {
                $this->eventually(fn() => $supervisor->wait(false));
                $row = $registry->getProcessInfo('managed');
                self::assertSame($generation, $row['generation']);
                self::assertNotNull($row['lastHeartbeatAt']);
                self::assertNull($row['lastHeartbeatDelayMs']);
                self::assertGreaterThanOrEqual($row['memoryUsage'], $row['memoryPeakUsage']);
                self::assertLessThan($parentPeak, $row['memoryPeakUsage']);
                if ($generation === 1) {
                    $supervisor->startProcess('managed');
                }
            }
            self::assertGreaterThanOrEqual($parentPeak, memory_get_peak_usage(true));
        } finally {
            $this->finish($supervisor);
        }
    }

    public function testUnboundEntryAndManualRegistrationPreservePeak(): void
    {
        $registry = new ProcessRegistry(32);
        $process = new class($this->config('free')->setArg($registry)) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                $reporter = $arg->registerCurrent('manual', 'manual', 'jobs');
                $reporter->heartBeat();
                $reporter->shutdown();
            }
        };
        $buffer = str_repeat('x', 8 * 1024 * 1024);
        unset($buffer);
        $parentPeak = memory_get_peak_usage(true);
        $exit = $this->reap($process->getSwooleProcess()->start());
        self::assertSame(0, $exit['code']);
        self::assertGreaterThanOrEqual($parentPeak, $registry->getProcessInfo('manual')['memoryPeakUsage']);
    }

    public function testShutdownStillNotifiesAfterHeartbeatTimerWasCleared(): void
    {
        $stops = new Atomic();
        $process = new class($this->config('cleared')->setArg($stops)) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                Timer::clearAll();
            }

            protected function onShutDown(): void
            {
                $this->getConfig()->getArg()->add();
            }
        };
        $registry = (new ProcessRegistry())->addProcess($process);
        $supervisor = new ProcessSupervisor($registry);
        $supervisor->start();
        try {
            $this->eventually(fn() => $supervisor->wait(false));
            self::assertSame(1, $stops->get());
            self::assertNotNull($registry->getProcessInfo('cleared')['shutdownAt']);
        } finally {
            $this->finish($supervisor);
        }
    }

    public function testNestedForkReportsIndependentlyWithoutRunningOuterShutdownHook(): void
    {
        $registry = new ProcessRegistry();
        $reaped = new Atomic();
        $closed = new Atomic();
        $config = $this->config('outer')->setEnableCoroutine(false)->setArg([$reaped, $closed, $registry]);
        $outer = new class($config) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                $registry = $arg[2];
                $child = new Process(static function () use ($registry): void {
                    $reporter = $registry->registerCurrent('outer/job/0', 'job', 'jobs');
                    $reporter->heartBeat();
                    usleep(ProcessReporter::HEARTBEAT_INTERVAL_MS * 1000);
                    $reporter->heartBeat();
                    $reporter->shutdown();
                }, false, 0);
                $pid = $child->start();
                $exit = Process::wait();
                if ($exit !== false && $exit['pid'] === $pid && $exit['code'] === 0 && $exit['signal'] === 0) {
                    $arg[0]->set($pid);
                }
            }

            protected function onShutDown(): void
            {
                $this->getConfig()->getArg()[1]->add();
            }
        };
        $supervisor = new ProcessSupervisor($registry->addProcess($outer));
        $supervisor->start();
        try {
            $this->eventually(fn() => $reaped->get() > 0);
            $parent = $registry->getProcessInfo('outer');
            $job = $registry->getProcessInfo('outer/job/0');
            self::assertSame($reaped->get(), $job['pid']);
            self::assertSame(function_exists('posix_getppid') ? $parent['pid'] : null, $job['parentPid']);
            self::assertNotNull($job['lastHeartbeatAt']);
            self::assertNotNull($job['lastHeartbeatDelayMs']);
            self::assertNotNull($job['shutdownAt']);
            self::assertNull($registry->getProcess('outer/job/0'));
            self::assertSame(0, $closed->get());
            self::assertNull($parent['shutdownAt']);
            $supervisor->shutdown();
            $this->eventually(fn() => $supervisor->wait(false));
            self::assertSame(1, $closed->get());
            self::assertNotNull($registry->getProcessInfo('outer')['shutdownAt']);
        } finally {
            $this->finish($supervisor);
        }
    }

    public function testUnboundProcessCanFinishNaturally(): void
    {
        foreach ([true, false] as $co) {
            $state = new Atomic();
            $process = new class($this->config('free')->setArg($state)->setEnableCoroutine($co)) extends AbstractProcess {
                protected function run(mixed $arg): void
                {
                    Timer::after(20, static fn() => $arg->add());
                }

                protected function onShutDown(): void
                {
                    $this->getConfig()->getArg()->add(10);
                }
            };
            $exit = $this->reap($process->getSwooleProcess()->start());
            self::assertSame(0, $exit['code']);
            self::assertSame(11, $state->get());
        }
    }

    #[TestWith([PipeType::STREAM])]
    #[TestWith([PipeType::DGRAM])]
    public function testUnboundProcessCanUsePipeDirectlyWithoutEventListener(PipeType $type): void
    {
        $config = $this->config('direct')->setPipeType($type)->setEnableCoroutine(false);
        $process = new class($config) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                $handle = $this->getSwooleProcess();
                $handle->setTimeout(1);
                if (!Event::isset($handle, SWOOLE_EVENT_READ) && $handle->read(4) === 'ping') {
                    $handle->write('pong');
                }
            }
        };
        $handle = $process->getSwooleProcess();
        $pid = $handle->start();
        try {
            $handle->setTimeout(1);
            self::assertSame(4, $handle->write('ping'));
            self::assertSame('pong', $handle->read(4));
        } finally {
            $exit = $this->reap($pid);
        }
        self::assertSame(0, $exit['code']);
    }

    public function testPipeReadableAndBusinessRemoval(): void
    {
        foreach ([PipeType::STREAM, PipeType::DGRAM] as $type) {
            $state = new Atomic();
            $config = $this->config('pipe')->setArg($state)->setPipeType($type)->setEnablePipeEvent(true);
            $process = new class($config) extends AbstractProcess {
                protected function run(mixed $arg): void
                {
                }

                protected function onPipeReadable(Process $process): void
                {
                    if ($process->read() === 'ping') {
                        $this->getConfig()->getArg()->add();
                    }
                    Event::del($process);
                    throw new RuntimeException('pipe');
                }

                protected function onException(Throwable $throwable): void
                {
                    if ($throwable->getMessage() === 'pipe') {
                        $this->getConfig()->getArg()->add(10);
                    }
                }
            };
            $r = new ProcessRegistry();
            $r->addProcess($process);
            $s = new ProcessSupervisor($r);
            $s->start();
            try {
                self::assertSame(4, $process->getSwooleProcess()->write('ping'));
                $this->eventually(fn() => $state->get() === 11);
                $s->stop('pipe');
                $this->eventually(fn() => $s->wait(false));
                self::assertNotNull($r->getProcessInfo('pipe')['shutdownAt']);
            } finally {
                $this->finish($s);
            }
        }
    }

    public function testSubclassCanExtendPipeAndHeartbeatCallbacks(): void
    {
        $ticks = new Atomic();
        $pipeCalls = new Atomic();
        $received = new Atomic();
        $config = $this->config('extended')->setArg([$ticks, $pipeCalls, $received])
            ->setPipeType(PipeType::DGRAM)->setEnablePipeEvent(true);
        $process = new class($config) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
            }

            protected function heartbeatTick(int $timerId): void
            {
                parent::heartbeatTick($timerId);
                $this->getConfig()->getArg()[0]->add();
            }

            protected function pipeReadable(Process $process): void
            {
                parent::pipeReadable($process);
                $this->getConfig()->getArg()[1]->add();
            }

            protected function onPipeReadable(Process $process): void
            {
                if ($process->read() === 'ping') {
                    $this->getConfig()->getArg()[2]->add();
                }
            }
        };
        $registry = (new ProcessRegistry())->addProcess($process);
        $supervisor = new ProcessSupervisor($registry);
        $supervisor->start();
        try {
            $pipe = $process->getSwooleProcess();
            self::assertSame(4, $pipe->write('ping'));
            $this->eventually(fn() => $pipeCalls->get() === 1 && $ticks->get() > 0);
            self::assertSame(1, $received->get());
            self::assertNotNull($registry->getProcessInfo('extended')['lastHeartbeatDelayMs']);
        } finally {
            $this->finish($supervisor);
        }
    }

    public function testBusinessCanThrowTheSameExceptionInTwoIndependentCallbacks(): void
    {
        $calls = new Atomic();
        $config = $this->config('pipe')->setArg($calls)->setPipeType(PipeType::DGRAM)
            ->setEnablePipeEvent(true)->setEnableCoroutine(false);
        $process = new class($config) extends AbstractProcess {
            private ProcessException $failure;

            protected function run(mixed $arg): void
            {
                $this->failure = new ProcessException($this, new RuntimeException('business'));
                throw $this->failure;
            }

            protected function onPipeReadable(Process $process): void
            {
                $process->read();
                Event::del($process);
                throw $this->failure;
            }

            protected function onException(Throwable $throwable): void
            {
                if ($throwable === $this->failure) {
                    $this->getConfig()->getArg()->add();
                }
            }
        };
        $handle = $process->getSwooleProcess();
        $pid = $handle->start();
        try {
            $this->eventually(fn() => $calls->get() === 1);
            self::assertSame(4, $handle->write('ping'));
        } finally {
            $exit = $this->reap($pid);
        }
        self::assertSame(0, $exit['code']);
        self::assertSame(2, $calls->get());
    }

    public function testLostHeartbeatDoesNotSuppressOrStopBusiness(): void
    {
        foreach ([true, false] as $beforeFirstBeat) {
            $registry = new class extends ProcessRegistry {
                public bool $beforeFirstBeat;
                public ProcessReporter $reporter;

                public function registerProcess(AbstractProcess $process): ProcessReporter
                {
                    $this->reporter = parent::registerProcess($process);
                    if ($this->beforeFirstBeat) {
                        $this->reporter->shutdown();
                    }
                    return $this->reporter;
                }
            };
            $registry->beforeFirstBeat = $beforeFirstBeat;
            $state = new Atomic();
            $process = new class($this->config('late')->setArg([$registry, $state])) extends AbstractProcess {
                protected function run(mixed $arg): void
                {
                    [$registry, $state] = $arg;
                    $registry->reporter->shutdown();
                    $state->add();
                    Timer::after(180, static fn() => $state->add(10));
                }

                protected function onShutDown(): void
                {
                    $this->getConfig()->getArg()[1]->add(100);
                }
            };
            $registry->addProcess($process);
            $s = new ProcessSupervisor($registry);
            try {
                $s->start();
                $this->eventually(fn() => $s->wait(false));
                self::assertSame(111, $state->get());
                $row = $registry->getProcessInfo('late');
                self::assertSame($beforeFirstBeat, $row['lastHeartbeatAt'] === null);
            } finally {
                $this->finish($s);
            }
        }
    }

    public function testPreparationFailureNotifiesWithoutEnteringRun(): void
    {
        $state = new Atomic();
        $process = new class($this->config('a')->setArg($state)) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                $arg->add(100);
            }

            protected function onException(Throwable $throwable): void
            {
                if ($throwable instanceof LogicException) {
                    $this->getConfig()->getArg()->add();
                }
            }

            protected function onShutDown(): void
            {
                $this->getConfig()->getArg()->add(10);
            }
        };
        $registry = new class extends ProcessRegistry {
            public function registerProcess(AbstractProcess $process): ProcessReporter
            {
                throw new LogicException('Registration failed.');
            }
        };
        $registry->addProcess($process);
        $exit = $this->reap($process->getSwooleProcess()->start());
        self::assertSame(0, $exit['code']);
        self::assertSame(11, $state->get());
    }

    public function testFirstHeartbeatAndShutdownFailuresStillNotifyOnceWithoutRunning(): void
    {
        $registry = new class extends ProcessRegistry {
            public Table $raw;

            public function registerProcess(AbstractProcess $process): ProcessReporter
            {
                $reporter = parent::registerProcess($process);
                // Simulate a missing row after successful registration, before the first beat.
                $this->raw->del('broken');
                return $reporter;
            }
        };
        $registry->raw = $this->rawTable($registry);
        $runs = new Atomic();
        $errors = new Atomic();
        $stops = new Atomic();
        $config = $this->config('broken')->setArg([$runs, $errors, $stops]);
        $process = new class($config) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                $arg[0]->add();
            }

            protected function onException(Throwable $throwable): void
            {
                if ($throwable::class === RuntimeException::class) {
                    $this->getConfig()->getArg()[1]->add();
                }
            }

            protected function onShutDown(): void
            {
                $this->getConfig()->getArg()[2]->add();
            }
        };
        $s = new ProcessSupervisor($registry->addProcess($process));
        try {
            $s->start();
            $this->eventually(fn() => $s->wait(false));
            self::assertNull($registry->getProcessInfo('broken'));
            self::assertSame(0, $runs->get());
            self::assertSame(2, $errors->get());
            self::assertSame(1, $stops->get());
        } finally {
            $this->finish($s);
        }
    }

    public function testOnlyUnhandledFailuresAreWrapped(): void
    {
        $process = new class($this->config('a')) extends AbstractProcess {
            public array $seen = [];
            public ?Throwable $replacement = null;

            protected function run(mixed $arg): void
            {
            }

            protected function onException(Throwable $throwable): void
            {
                $this->seen[] = $throwable;
                throw $this->replacement ?? $throwable;
            }

            public function failWith(Throwable $error): void
            {
                $this->dispatchException($error);
            }
        };
        $raw = new RuntimeException('raw');
        $wrapped = $this->throws(ProcessException::class, fn() => $process->failWith($raw));
        self::assertSame($raw, $wrapped->getPrevious());
        self::assertSame($wrapped, $this->throws(ProcessException::class, fn() => $process->failWith($wrapped)));
        $process->replacement = new LogicException('replacement');
        $other = $this->throws(ProcessException::class, fn() => $process->failWith($raw));
        self::assertSame($process->replacement, $other->getPrevious());
        self::assertSame([$raw, $wrapped, $raw], $process->seen);
    }

    public function testRealServerAndNativeWorker(): void
    {
        $output = $this->runServerFixture('server.php');
        [$started, $rows, $titlesSupported] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThan(0, $started);
        if ($titlesSupported) {
            self::assertSame(1, $started, 'The custom process should use its configured CLI title.');
        }
        self::assertSame('es-custom', $rows['server/0']['processName']);
        self::assertNotSame($rows['worker/0']['pid'], $rows['server/0']['pid']);
        foreach (['worker/0', 'server/0'] as $id) {
            self::assertNotNull($rows[$id]['lastHeartbeatDelayMs']);
            self::assertSame(1, $rows[$id]['generation']);
        }
    }

    public function testAsyncReloadRejectsLateHeartbeatAndShutdownFromOldWorker(): void
    {
        $output = $this->runServerFixture('reload.php');
        $lines = explode(PHP_EOL, trim($output));
        self::assertCount(2, $lines, $output);
        $old = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
        $new = json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('worker/0', $old['original']['processId']);
        self::assertSame(1, $old['original']['generation']);
        self::assertNotNull($old['original']['lastHeartbeatDelayMs']);
        self::assertNotSame($old['original']['pid'], $new['pid']);

        // The retiring worker observed generation 2 while it was still running.
        $replacement = $old['replacement'];
        self::assertSame('worker/0', $replacement['processId']);
        self::assertSame(2, $replacement['generation']);
        self::assertSame($new['pid'], $replacement['pid']);
        self::assertNotNull($replacement['lastHeartbeatAt']);
        self::assertNull($replacement['shutdownAt']);
        self::assertFalse($old['lateAccepted']);
        self::assertSame($replacement, $old['afterBeat']);
        self::assertSame($replacement, $old['afterShutdown']);

        // The replacement reports again after the old PID has gone away.
        self::assertTrue($new['accepted']);
        self::assertSame('worker/0', $new['current']['processId']);
        self::assertSame(2, $new['current']['generation']);
        self::assertSame($new['pid'], $new['current']['pid']);
        self::assertNull($new['current']['shutdownAt']);
        self::assertGreaterThan($replacement['lastHeartbeatAt'], $new['current']['lastHeartbeatAt']);
    }

    private function runServerFixture(string $fixture): string
    {
        $cmd = [PHP_BINARY, __DIR__ . '/fixtures/' . $fixture];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($proc);
        try {
            $deadline = microtime(true) + 9;
            do {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            if ($status['running']) {
                proc_terminate($proc);
                self::fail('Server did not shut down.');
            }
            $output = stream_get_contents($pipes[1]);
            self::assertSame(0, $status['exitcode'], $output);
            return $output;
        } finally {
            fclose($pipes[1]);
            proc_close($proc);
        }
    }
}
