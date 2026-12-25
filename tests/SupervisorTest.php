<?php

declare(strict_types=1);

namespace EasySwoole\Process\Tests;

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\PipeType;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessReporter;
use EasySwoole\Process\ProcessSupervisor;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Atomic;
use Swoole\Process;
use Swoole\Timer;

final class SupervisorTest extends ProcessTestCase
{
    public function testPreflightAndOwnerBoundaries(): void
    {
        $r = new ProcessRegistry();
        $s = new ProcessSupervisor($r);
        self::assertFalse($s->hasChildren());
        self::assertSame($r, $s->getRegistry());
        $this->throws(LogicException::class, fn() => $s->start());
        $this->throws(LogicException::class, fn() => $s->wait(false));
        $this->throws(LogicException::class, fn() => $s->shutdown());
        $flags = new Atomic();
        $r->addProcess(new class($this->config('0')->setArg([$s, $flags])) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                [$s, $flags] = $arg;
                foreach ([$s->hasChildren(...), $s->wait(...), $s->shutdown(...)] as $operation) {
                    try {
                        $operation();
                    } catch (LogicException) {
                        $flags->add();
                    }
                }
            }
        });
        $s->start();
        try {
            $this->eventually(fn() => $flags->get() === 3);
            $this->throws(LogicException::class, fn() => $s->run());
            $this->throws(LogicException::class, fn() => (new ProcessSupervisor($r))->start());
            $this->throws(LogicException::class, fn() => $r->addProcess($this->idle($this->config('b'))));
            $this->throws(LogicException::class, fn() => $s->startProcess('0'));
            $this->throws(InvalidArgumentException::class, fn() => $s->startProcess('missing'));
            self::assertFalse($s->stop('missing'));
            self::assertFalse($s->kill('missing'));
            self::assertFalse($s->restart('missing'));
            self::assertFalse($s->wait(false));
            self::assertTrue($s->hasChildren());
            $s->shutdown();
            $s->shutdown();
            self::assertFalse($s->restart('0'));
            $this->eventually(fn() => $s->wait(false));
            self::assertFalse($s->hasChildren());
            self::assertFalse($s->wait());
            self::assertFalse($s->kill('0'));
            $this->throws(LogicException::class, fn() => $s->startProcess('0'));
        } finally {
            $this->finish($s);
        }
    }

    public function testFirstHandleFailureLeavesRegistrationClosed(): void
    {
        $registry = new ProcessRegistry();
        $registry->addProcess($this->idle($this->config('a')->setRedirectStdinStdout(true)));
        $supervisor = new ProcessSupervisor($registry);
        $this->throws(InvalidArgumentException::class, $supervisor->start(...));
        self::assertFalse($supervisor->hasChildren());
        self::assertFalse($supervisor->stop('a'));
        $this->throws(LogicException::class, fn() => $registry->addProcess($this->idle($this->config('b'))));
    }

    public function testBatchStartIdentifiesTheInvalidPipeAndKeepsEarlierChildren(): void
    {
        $registry = new ProcessRegistry();
        $invalid = $this->idle($this->config('orders/1')->setRedirectStdinStdout(true));
        $registry->addProcess($this->idle($this->config('orders/0')))
            ->addProcess($invalid)
            ->addProcess($this->idle($this->config('orders/2')));
        $supervisor = new ProcessSupervisor($registry);
        try {
            $error = $this->throws(InvalidArgumentException::class, $supervisor->start(...));
            self::assertStringContainsString('[orders/1]', $error->getMessage());
            self::assertStringContainsString(str_replace("\0", ' ', $invalid::class), $error->getMessage());
            self::assertStringContainsString('Redirection requires STREAM without Pipe events.', $error->getMessage());
            self::assertTrue($supervisor->hasChildren());
            self::assertFalse($supervisor->stop('orders/1'));
            self::assertFalse($supervisor->stop('orders/2'));
        } finally {
            $this->finish($supervisor);
        }
    }

    #[TestWith([PipeType::NONE])]
    #[TestWith([PipeType::STREAM])]
    #[TestWith([PipeType::DGRAM])]
    public function testRepeatedCrashesReuseOneHandleAndOneRow(PipeType $pipe): void
    {
        $registry = new ProcessRegistry(32);
        $consumer = new class($this->config('consumer')->setPipeType($pipe)) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                if ($this->getConfig()->getPipeType() !== PipeType::NONE) {
                    $this->getSwooleProcess()->write(pack('N', getmypid()));
                }
                // An unexpected death leaves the decision to the exit callback.
                Process::kill(getmypid(), SIGKILL);
            }
        };
        $handle = $consumer->getSwooleProcess();
        $s = new ProcessSupervisor($registry->addProcess($consumer));
        $exits = 0;
        $s->onProcessExit(static function ($process, int $pid, int $code, int $signal) use (
            &$exits, $registry, $handle, $pipe
        ): bool {
            ++$exits;
            self::assertSame(SIGKILL, $signal);
            self::assertSame($handle, $process->getSwooleProcess());
            $rows = $registry->getProcessInfoList();
            self::assertSame(['consumer'], array_keys($rows));
            $row = $rows['consumer'];
            self::assertSame($exits, $row['generation']);
            self::assertSame($pid, $row['pid']);
            self::assertNotNull($row['lastHeartbeatAt']);
            self::assertNull($row['shutdownAt']);
            if ($pipe !== PipeType::NONE) {
                $handle->setTimeout(1);
                self::assertSame(pack('N', $pid), $handle->read(4));
            }
            return $exits < 20;
        });
        try {
            $s->start();
            for ($i = 1; $i <= 20; ++$i) {
                $this->eventually(fn() => $s->wait(false));
                self::assertSame($i, $exits);
            }
            self::assertFalse($s->hasChildren());
            self::assertFalse($s->wait(false));
        } finally {
            $this->finish($s);
        }
    }

    public function testDeathBeforeRegistrationIsReapedWithoutConsumingAGeneration(): void
    {
        $registry = new class extends ProcessRegistry {
            public Atomic $attempts;

            public function registerProcess(AbstractProcess $process): ProcessReporter
            {
                if ($this->attempts->add() === 1) {
                    Process::kill(getmypid(), SIGKILL);
                }
                return parent::registerProcess($process);
            }
        };
        $registry->attempts = new Atomic();
        $s = new ProcessSupervisor($registry->addProcess($this->idle($this->config('early'))));
        $exits = [];
        $s->onProcessExit(static function ($process, int $pid, int $code, int $signal) use (&$exits, $registry): bool {
            $exits[] = [$signal, $registry->getProcessInfo('early')];
            return count($exits) === 1;
        });
        try {
            $s->start();
            $this->eventually(fn() => $s->wait(false));
            self::assertSame([[SIGKILL, null]], $exits);
            $this->eventually(fn() => $registry->getProcessInfo('early') !== null);
            self::assertSame(1, $registry->getProcessInfo('early')['generation']);
            self::assertSame(2, $registry->attempts->get());
        } finally {
            $this->finish($s);
        }
    }

    public function testRestartOnlyReplacesTheSelectedInstanceOfTheSameClass(): void
    {
        $registry = new ProcessRegistry();
        $handles = [];
        foreach (['a', 'b', 'c'] as $id) {
            $process = $this->idle($this->config($id));
            $registry->addProcess($process);
            $handles[$id] = $process->getSwooleProcess();
        }
        self::assertCount(3, array_unique(array_map('spl_object_id', $handles)));
        $s = new ProcessSupervisor($registry);
        try {
            $s->start();
            $this->eventually(fn() => count($registry->getProcessInfoList()) === 3);
            $before = $registry->getProcessInfoList();
            self::assertTrue($s->restart('b'));
            $this->eventually(fn() => $s->wait(false));
            $this->eventually(fn() => $registry->getProcessInfo('b')['generation'] === 2);
            $after = $registry->getProcessInfoList();
            foreach (['a', 'c'] as $id) {
                self::assertSame($before[$id]['pid'], $after[$id]['pid']);
                self::assertSame(1, $after[$id]['generation']);
            }
            self::assertSame($handles['b']->pid, $after['b']['pid']);
            self::assertCount(3, array_unique(array_column($after, 'pid')));
        } finally {
            $this->finish($s);
        }
    }

    public function testNativeExitCodeIsDeliveredOnlyToLastCallback(): void
    {
        $process = new class($this->config('job')->setEnableCoroutine(false)) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                $this->getSwooleProcess()->exit(42);
            }
        };
        $s = new ProcessSupervisor((new ProcessRegistry())->addProcess($process));
        $exits = [];
        $s->onProcessExit(static fn() => self::fail('Replaced callback was called.'));
        $s->onProcessExit(static function ($process, int $pid, int $code, int $signal) use (&$exits): bool {
            $exits[] = [$pid, $code, $signal];
            return false;
        });
        try {
            $s->start();
            $pid = $process->getSwooleProcess()->pid;
            $this->eventually(fn() => $s->wait(false));
            self::assertSame([[$pid, 42, 0]], $exits);
            self::assertFalse($s->hasChildren());
        } finally {
            $this->finish($s);
        }
    }

    public function testStrongKillAndRestartPriority(): void
    {
        $r = new ProcessRegistry();
        $process = $this->idle($this->config('a'));
        $handle = $process->getSwooleProcess();
        $r->addProcess($process);
        $s = new ProcessSupervisor($r);
        $exits = [];
        $s->onProcessExit(static function ($definition, $pid, $code, $signal) use (&$exits): bool {
            $exits[] = [$definition, $pid, $signal];
            return true;
        });
        $s->start();
        try {
            $this->eventually(fn() => $r->getProcessInfo('a') !== null);
            $pid = $r->getProcessInfo('a')['pid'];
            self::assertTrue(Process::kill($pid, SIGKILL));
            $this->eventually(fn() => $s->wait(false));
            self::assertSame([[$process, $pid, SIGKILL]], $exits);
            $this->eventually(fn() => $r->getProcessInfo('a')['generation'] === 2);
            self::assertSame($handle, $process->getSwooleProcess());
            self::assertTrue($s->restart('a'));
            self::assertTrue($s->restart('a'));
            $this->eventually(fn() => $s->wait(false));
            $this->eventually(fn() => $r->getProcessInfo('a')['generation'] === 3);
            self::assertTrue($s->restart('a'));
            self::assertTrue($s->stop('a'));
            self::assertTrue($s->stop('a'));
            self::assertFalse($s->restart('a'));
            $this->eventually(fn() => $s->wait(false));
            self::assertFalse($s->hasChildren());
            self::assertCount(3, $exits);
            $new = $s->startProcess('a');
            $this->eventually(fn() => $r->getProcessInfo('a')['pid'] === $new);
            self::assertTrue($s->kill('a'));
            self::assertTrue($s->kill('a'));
            self::assertTrue($s->stop('a'));
            self::assertFalse($s->restart('a'));
            $this->eventually(fn() => $s->wait(false));
            self::assertFalse($s->hasChildren());
            self::assertNull($r->getProcessInfo('a')['shutdownAt']);
            self::assertSame(4, $r->getProcessInfo('a')['generation']);
        } finally {
            $this->finish($s);
        }
    }

    public function testShutdownCanEscalateWhileBusinessIsDraining(): void
    {
        $r = new ProcessRegistry();
        $ready = new Atomic();
        $r->addProcess(new class($this->config('a')->setArg($ready)) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                Timer::tick(1000, static function (): void {});
                $arg->set(1);
            }
        });
        $s = new ProcessSupervisor($r);
        $s->onProcessExit(static fn() => true)->start();
        try {
            $this->eventually(fn() => $ready->get() === 1);
            $s->restart('a');
            $s->shutdown();
            $this->eventually(fn() => $r->getProcessInfo('a')['shutdownAt'] !== null);
            self::assertFalse($s->wait(false));
            self::assertTrue($s->kill('a'));
            $this->eventually(fn() => $s->wait(false));
            self::assertFalse($s->hasChildren());
        } finally {
            $this->finish($s);
        }
    }

    public function testLastExitCannotReenterAndCallbackCanClose(): void
    {
        $r = new ProcessRegistry();
        $r->addProcess($this->idle($this->config('0')));
        $s = new ProcessSupervisor($r);
        $s->onProcessExit(function () use ($s): bool {
            self::assertFalse($s->hasChildren());
            $this->throws(LogicException::class, fn() => $s->wait(false));
            $this->throws(LogicException::class, fn() => $s->wait());
            $this->throws(LogicException::class, fn() => $s->startProcess('0'));
            $s->shutdown();
            return true;
        })->start();
        try {
            $s->restart('0');
            $this->eventually(fn() => $s->wait(false));
            self::assertFalse($s->hasChildren());
        } finally {
            $this->finish($s);
        }
    }

    public function testCallbackExceptionReleasesDecisionAndDoesNotRestart(): void
    {
        $r = new ProcessRegistry();
        $r->addProcess($this->idle($this->config('a')));
        $s = new ProcessSupervisor($r);
        $failure = new RuntimeException('exit callback');
        $s->onProcessExit(static fn() => throw $failure)->start();
        try {
            $s->kill('a');
            self::assertSame($failure, $this->throws(RuntimeException::class, fn() => $s->wait()));
            self::assertFalse($s->hasChildren());
            $s->onProcessExit(null);
            self::assertGreaterThan(0, $s->startProcess('a'));
        } finally {
            $this->finish($s);
        }
    }

    public function testRunSkipsUnknownPidAndHonorsOnlyOneRestart(): void
    {
        $other = new Process(static function (): void {}, false, 0);
        $unknown = $other->start();
        $r = new ProcessRegistry();
        $r->addProcess(new class($this->config('a')) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
                Timer::after(50, static fn() => Process::kill(getmypid(), SIGTERM));
            }
        });
        $s = new ProcessSupervisor($r);
        $pids = [];
        $s->onProcessExit(static function ($process, int $pid) use (&$pids): bool {
            $pids[] = $pid;
            return count($pids) === 1;
        });
        try {
            $s->run();
            self::assertCount(2, $pids);
            self::assertNotContains($unknown, $pids);
            self::assertSame(2, $r->getProcessInfo('a')['generation']);
            self::assertFalse($s->hasChildren());
        } finally {
            $this->finish($s);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testWaitSkipsConsecutiveUnknownPidsInOneCall(bool $blocking): void
    {
        $rounds = $this->scriptedSupervisor($blocking ? 'blocking' : 'nonblocking');
        $calls = array_fill(0, 3, $blocking);
        // Each row records the result, pending children, notified PIDs and native blocking flags.
        self::assertSame([false, true, [], $calls], $rounds[0]);
        self::assertSame([true, false, [1003], $calls], $rounds[1]);
    }

    public function testShutdownContinuesAfterSignalFailureAndRetriesOnlyTheFailedTarget(): void
    {
        [$error, $first, $signals, $exits, $pending] = $this->scriptedSupervisor('shutdown');
        self::assertStringContainsString('consumer', $error);
        self::assertStringContainsString('1003', $error);
        self::assertSame([[1003, SIGTERM], [1006, SIGTERM]], $first);
        self::assertSame([...$first, [1003, SIGTERM]], $signals);
        self::assertSame([1003, 1006], $exits);
        self::assertFalse($pending);
    }

    private function scriptedSupervisor(string $mode): array
    {
        $cmd = [PHP_BINARY, '-n', __DIR__ . '/fixtures/wait.php', $mode];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($proc);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($proc);
        if ($status === 77) {
            self::markTestSkipped('Statically linked Swoole cannot be replaced in the isolated CLI.');
        }
        self::assertSame(0, $status, $output);
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testNonBlockingWaitConsumesUnknownPidWithoutNotification(): void
    {
        $r = new ProcessRegistry();
        $r->addProcess($this->idle($this->config('consumer')));
        $s = new ProcessSupervisor($r);
        $exits = [];
        $s->onProcessExit(static function ($process, int $pid) use (&$exits): bool {
            $exits[] = $pid;
            return false;
        })->start();
        try {
            $this->eventually(fn() => $r->getProcessInfo('consumer') !== null);
            $other = new Process(static function (): void {}, false, 0);
            $other->start();
            $pid = $r->getProcessInfo('consumer')['pid'];
            $s->kill('consumer');
            $this->eventually(fn() => $s->wait(false));
            self::assertSame([$pid], $exits);
            self::assertFalse($s->hasChildren());
        } finally {
            $this->finish($s);
            // A fast managed exit may have arrived first.
            while (Process::wait()) {
            }
        }
    }

    public function testRunReportsInterruptedWaitWithoutLosingChild(): void
    {
        $registry = (new ProcessRegistry())->addProcess($this->idle($this->config('a')));
        $s = new class($registry) extends ProcessSupervisor {
            private bool $interrupted = false;

            public function wait(bool $blocking = true): bool
            {
                if ($blocking && !$this->interrupted) {
                    $this->interrupted = true;
                    return false;
                }
                return parent::wait($blocking);
            }
        };
        try {
            $this->throws(RuntimeException::class, fn() => $s->run());
            self::assertTrue($s->hasChildren());
            self::assertTrue($s->kill('a'));
            $this->eventually(fn() => $s->wait(false));
            self::assertFalse($s->hasChildren());
        } finally {
            $this->finish($s);
        }
    }

    public function testFailedRestartDoesNotRetryOrCreateAnotherExit(): void
    {
        $failure = new RuntimeException('start failed');
        $handle = $this->createMock(Process::class);
        $handle->expects(self::once())->method('start')->willThrowException($failure);
        $process = new class($this->config('a')) extends AbstractProcess {
            public ?Process $replacement = null;

            public function getSwooleProcess(): Process
            {
                return $this->replacement ?? parent::getSwooleProcess();
            }

            protected function run(mixed $arg): void {}
        };
        $s = new ProcessSupervisor((new ProcessRegistry())->addProcess($process));
        $calls = 0;
        $s->onProcessExit(static function () use (&$calls, $process, $handle): bool {
            ++$calls;
            $process->replacement = $handle;
            return true;
        });
        try {
            $s->start();
            self::assertTrue($s->restart('a'));
            $error = $this->throws(RuntimeException::class, fn() => $this->eventually(fn() => $s->wait(false)));
            self::assertSame($failure, $error);
            self::assertSame(1, $calls);
            self::assertFalse($s->hasChildren());
            self::assertFalse($s->wait(false));
        } finally {
            $this->finish($s);
        }
    }

    public function testPartialStartPreservesEarlierChildren(): void
    {
        $r = new ProcessRegistry();
        $r->addProcess($this->idle($this->config('a')));
        $handle = $this->createMock(Process::class);
        $handle->expects(self::once())->method('start')->willReturn(false);
        $failed = $this->getMockBuilder(AbstractProcess::class)
            ->setConstructorArgs([$this->config('b')])
            ->onlyMethods(['getSwooleProcess', 'run'])->getMock();
        $failed->expects(self::once())->method('getSwooleProcess')->willReturn($handle);
        $r->addProcess($failed)->addProcess($this->idle($this->config('c')));
        $s = new ProcessSupervisor($r);
        try {
            $error = $this->throws(RuntimeException::class, fn() => $s->start());
            self::assertStringContainsString('[b]', $error->getMessage());
            self::assertTrue($s->hasChildren());
            self::assertFalse($s->stop('c'));
            self::assertGreaterThan(0, $s->startProcess('c'));
            $this->throws(LogicException::class, fn() => $s->start());
        } finally {
            $this->finish($s);
        }
    }
}
