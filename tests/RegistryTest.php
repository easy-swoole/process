<?php

declare(strict_types=1);

namespace EasySwoole\Process\Tests;

use EasySwoole\Process\Exception\ProcessException;
use EasySwoole\Process\Internal\ProcessTable;
use EasySwoole\Process\PipeType;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessSupervisor;
use EasySwoole\Process\Socket\TcpProcessConfig;
use EasySwoole\Process\Socket\UnixProcessConfig;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Swoole\Process;
use Swoole\Server;
use TypeError;

final class RegistryTest extends ProcessTestCase
{
    public function testConfiguration(): void
    {
        $config = new ProcessConfig();
        self::assertNotSame((new ProcessConfig())->getProcessId(), $config->getProcessId());
        self::assertSame('', $config->getProcessName());
        self::assertSame('', $config->getProcessGroup());
        self::assertNull($config->getArg());
        self::assertTrue($config->isEnableCoroutine());
        self::assertSame(PipeType::NONE, $config->getPipeType());
        self::assertFalse($config->isEnablePipeEvent());
        self::assertFalse($config->isRedirectStdinStdout());
        foreach (['', ' ', '　', "\0a", str_repeat('a', 64)] as $id) {
            $this->throws(InvalidArgumentException::class, fn() => new ProcessConfig($id));
        }
        $this->throws(InvalidArgumentException::class, fn() => new ProcessRegistry(0));

        foreach ([new TcpProcessConfig('::1', 0), new UnixProcessConfig('/tmp/unused')] as $socket) {
            self::assertTrue($socket->isEnableCoroutine());
            self::assertTrue($socket->isAsyncCallback());
            self::assertSame(2048, $socket->getBacklog());
            self::assertSame($socket, $socket->setArg('a')->setBacklog(50)->setAsyncCallback(false));
            self::assertSame(50, $socket->getBacklog());
            self::assertFalse($socket->isAsyncCallback());
            $this->throws(InvalidArgumentException::class, fn() => $socket->setEnableCoroutine(false));
            self::assertTrue($socket->isEnableCoroutine());
        }
        self::assertTrue((new TcpProcessConfig('127.0.0.1', 0))->isReusePort());
    }

    public function testNameAndGroupLimitsApplyAtRegistration(): void
    {
        $registry = new ProcessRegistry();
        $config = $this->config('a')->setProcessName(str_repeat('名', 86));
        $process = $this->idle($config);
        $this->throws(InvalidArgumentException::class, fn() => $registry->addProcess($process));
        $config->setProcessName(str_repeat('n', 256))->setProcessGroup(str_repeat('组', 43));
        $this->throws(InvalidArgumentException::class, fn() => $registry->addProcess($process));
        $config->setProcessGroup(str_repeat('g', 128));
        $registry->addProcess($process);
        self::assertSame($process, $registry->getProcess('a'));
    }

    public function testPipeOptionsCanBeSetInEitherOrder(): void
    {
        $config = $this->config('pipe');
        $this->throws(TypeError::class, fn() => $config->setPipeType(1));
        $config->setEnablePipeEvent(true)->setPipeType(PipeType::DGRAM);
        $process = $this->idle($config);
        (new ProcessRegistry())->addProcess($process);
        self::assertInstanceOf(Process::class, $process->getSwooleProcess());

        $redirect = (new ProcessConfig())->setRedirectStdinStdout(true)->setPipeType(PipeType::STREAM);
        self::assertInstanceOf(Process::class, $this->idle($redirect)->getSwooleProcess());
    }

    public function testStandaloneProcessRejectsInvalidPipeBeforeCreatingHandle(): void
    {
        $config = (new ProcessConfig())->setEnablePipeEvent(true);
        $process = $this->idle($config);
        $this->throws(InvalidArgumentException::class, $process->getSwooleProcess(...));
        $config->setEnablePipeEvent(false)->setRedirectStdinStdout(true);
        $this->throws(InvalidArgumentException::class, $process->getSwooleProcess(...));
        $config->setPipeType(PipeType::DGRAM);
        $this->throws(InvalidArgumentException::class, $process->getSwooleProcess(...));
        $config->setPipeType(PipeType::STREAM)->setEnablePipeEvent(true);
        $this->throws(InvalidArgumentException::class, $process->getSwooleProcess(...));
        self::assertTrue($config->isRedirectStdinStdout());
        self::assertTrue($config->isEnablePipeEvent());
        $config->setRedirectStdinStdout(false);
        self::assertSame(PipeType::STREAM, $config->getPipeType());
        $handle = $process->getSwooleProcess();
        self::assertSame($handle, $process->getSwooleProcess());
    }

    public function testDefinitionOwnershipAndSources(): void
    {
        $registry = new ProcessRegistry();
        $config = new ProcessConfig('0');
        $a = $this->idle($config);
        $config->setProcessName('0')->setProcessGroup('  ');
        $this->throws(InvalidArgumentException::class, fn() => $registry->addProcess($a));
        $config->setProcessGroup('0');
        $handle = $a->getSwooleProcess();
        $b = $this->idle($this->config('b'));
        self::assertSame($a::class, $b::class);
        $registry->addProcess($a)->addProcess($b);
        self::assertSame($handle, $a->getSwooleProcess());
        self::assertSame([0 => $a, 'b' => $b], $registry->getProcessList());
        self::assertSame([], $registry->getProcessInfoList());
        self::assertNull($registry->getProcessInfo('0'));
        $other = new ProcessRegistry();
        $this->throws(LogicException::class, fn() => $other->addProcess($a));
        $this->throws(LogicException::class, fn() => $registry->addProcess($this->idle($config)));
        $this->throws(LogicException::class, fn() => $registry->registerCurrent('0', 'w', 'g'));
        $registry->registerCurrent('worker', 'w', 'g');
        $this->throws(LogicException::class, fn() => $registry->addProcess($this->idle($this->config('worker'))));
        self::assertNull($other->getProcessInfo('worker'));
    }

    public function testDefinitionCannotReuseKeyRegisteredInAnotherProcess(): void
    {
        $registry = new ProcessRegistry();
        $worker = new Process(static function () use ($registry): void {
            $registry->registerCurrent('worker/0', 'worker', 'http');
        }, false, 0);
        $pid = $worker->start();
        $this->reap($pid);
        $before = $registry->getProcessInfo('worker/0');
        self::assertSame($pid, $before['pid']);

        $definition = $this->idle($this->config('worker/0'));
        $this->throws(LogicException::class, fn() => $registry->addProcess($definition));
        self::assertNull($registry->getProcess('worker/0'));
        self::assertSame($before, $registry->getProcessInfo('worker/0'));
    }

    public function testReporterBaselineAndShutdown(): void
    {
        $r = new ProcessRegistry(32);
        $id = str_repeat('k', 63);
        $name = str_repeat('n', 256);
        $group = str_repeat('g', 128);
        $this->throws(InvalidArgumentException::class, fn() => $r->registerCurrent($id, "$name!", $group));
        $this->throws(InvalidArgumentException::class, fn() => $r->registerCurrent($id, '0', "\t"));
        $p = $r->registerCurrent($id, $name, $group);
        self::assertSame(1, $p->getGeneration());
        self::assertNull($r->getProcessInfo($id)['lastHeartbeatAt']);
        self::assertTrue($p->heartBeat());
        $first = $r->getProcessInfo($id);
        self::assertSame($group, $first['processGroup']);
        self::assertSame($name, $first['processName']);
        self::assertNull($first['maxHeartbeatDelayMs']);
        self::assertNull($first['lastHeartbeatDelayMs']);
        self::assertGreaterThan(0, $first['memoryUsage']);
        self::assertTrue($p->heartBeat());
        self::assertSame(0, $r->getProcessInfo($id)['maxHeartbeatDelayMs']);
        usleep(140000);
        $p->heartBeat();
        $delayed = $r->getProcessInfo($id);
        self::assertGreaterThanOrEqual(35, $delayed['lastHeartbeatDelayMs']);
        $p->heartBeat();
        $p->shutdown();
        $last = $r->getProcessInfo($id);
        self::assertSame($delayed['maxHeartbeatDelayAt'], $last['maxHeartbeatDelayAt']);
        self::assertNotNull($last['shutdownAt']);
        $p->shutdown();
        self::assertFalse($p->heartBeat());
        self::assertSame([$id => $last], $r->getProcessInfoList());
        $this->throws(LogicException::class, fn() => $r->registerCurrent($id, 'new', 'g'));
    }

    public function testLookupDoesNotValidateRegistrationInputOrAliasOverlongKeys(): void
    {
        $registry = new ProcessRegistry(32);
        $id = str_repeat('q', 63);
        $registry->registerCurrent($id, 'worker', 'http');
        foreach (['', '　', "a\0b", $id . '1', $id . '178'] as $missing) {
            self::assertNull($registry->getProcessInfo($missing));
        }
        self::assertSame($id, $registry->getProcessInfo($id)['processId']);
        $this->throws(InvalidArgumentException::class, fn() => $registry->registerCurrent($id . '1', 'w', 'g'));
    }

    public function testInheritedReporterCannotStopOrSampleTheParent(): void
    {
        $registry = new ProcessRegistry(32);
        $reporter = $registry->registerCurrent('parent', 'worker', 'http');
        $before = $registry->getProcessInfo('parent');
        $child = new Process(static function () use ($reporter): void {
            $reporter->heartBeat();
            $reporter->shutdown();
        }, false, 0);
        $exit = $this->reap($child->start());
        self::assertSame(0, $exit['code']);
        self::assertSame($before, $registry->getProcessInfo('parent'));
        self::assertTrue($reporter->heartBeat());
        $reporter->shutdown();
        self::assertNotNull($registry->getProcessInfo('parent')['shutdownAt']);
    }

    public function testMissingRegistrationDiffersFromAnUnknownLookup(): void
    {
        $registry = new ProcessRegistry(32);
        $reporter = $registry->registerCurrent('worker', 'worker', 'http');
        self::assertTrue($this->rawTable($registry)->del('worker'));
        self::assertNull($registry->getProcessInfo('worker'));
        $this->throws(RuntimeException::class, $reporter->heartBeat(...));
        $this->throws(RuntimeException::class, $reporter->shutdown(...));
        self::assertFalse($reporter->heartBeat());
    }

    public function testOverlappingWorkersRejectOldReporterAndInheritedPid(): void
    {
        $r = new ProcessRegistry();
        $old = $r->registerCurrent('0', 'old', 'g');
        $old->heartBeat();
        $next = new Process(static function () use ($old, $r): void {
            if ($old->heartBeat()) {
                return;
            }
            $new = $r->registerCurrent('0', 'new', 'g');
            $new->heartBeat();
        }, false, 0);
        $pid = $next->start();
        $this->reap($pid);
        self::assertFalse($old->heartBeat());
        $old->shutdown();
        $row = $r->getProcessInfoList()[0];
        self::assertSame('0', $row['processId']);
        self::assertSame(1, $old->getGeneration());
        self::assertSame(2, $row['generation']);
        self::assertSame($pid, $row['pid']);
        self::assertNull($row['shutdownAt']);
        self::assertNotNull($row['lastHeartbeatAt']);
    }

    public function testLateWritesCannotLeakAcrossGenerations(): void
    {
        $table = new ProcessTable(64);
        $pid = getmypid();
        $registration = ['processName' => 'w', 'processGroup' => 'g', 'custom' => false];
        for ($i = 1; $i <= 10000; ++$i) {
            $generation = $table->register('w', $pid, $registration);
        }
        self::assertSame(10000, $generation);
        self::assertCount(1, $table->all());
        $sample = ['lastHeartbeatAt' => 123, 'memoryUsage' => 456];
        $table->heartBeat('w', $generation, $sample);
        $table->shutdown('w', $generation, 789);
        // Simulate the old worker resuming between the identity check and the partial set().
        $raw = (new ReflectionProperty($table, 'table'))->getValue($table);
        $raw->set('w', ['heartbeatGeneration' => 9999, 'lastHeartbeatAt' => 1]);
        $raw->set('w', ['shutdownGeneration' => 9999, 'shutdownAt' => 2]);
        $row = $table->get('w');
        self::assertSame(10000, $row['generation']);
        self::assertNull($row['shutdownAt']);
        self::assertNull($row['lastHeartbeatAt']);
        self::assertNull($row['memoryUsage']);
        $table->heartBeat('w', $generation, $sample);
        self::assertSame(456, $table->get('w')['memoryUsage']);
        $raw->set('w', ['pid' => 0]);
        $this->throws(RuntimeException::class, fn() => $table->get('w'));
    }

    public function testMatchingReporterChecksOwnershipWhileReadsAndRegistrationCheckFullIdentity(): void
    {
        $table = new ProcessTable(32);
        $registration = ['processName' => 'worker', 'processGroup' => 'http', 'custom' => false];
        $generation = $table->register('w', getmypid(), $registration);
        $raw = (new ReflectionProperty($table, 'table'))->getValue($table);
        // Only metadata is damaged. The writer still owns this PID and generation.
        $raw->set('w', ['registeredAt' => 0]);
        self::assertTrue($table->heartBeat('w', $generation, ['lastHeartbeatAt' => 123]));
        $table->shutdown('w', $generation, 456);
        self::assertSame(456, $raw->get('w', 'shutdownAt'));
        $this->throws(RuntimeException::class, fn() => $table->get('w'));
        $this->throws(RuntimeException::class, $table->all(...));
        $this->throws(RuntimeException::class, fn() => $table->register('w', getmypid(), $registration));
        self::assertSame($generation, $raw->get('w', 'generation'));
    }

    public function testCorruptRowIsReportedAndFailedShutdownStillClosesLocalReporter(): void
    {
        $registry = new ProcessRegistry();
        $reporter = $registry->registerCurrent('worker', 'worker', 'http');
        $table = $this->rawTable($registry);
        self::assertTrue($table->set('worker', ['pid' => 0]));
        $this->throws(RuntimeException::class, fn() => $reporter->heartBeat());
        $this->throws(RuntimeException::class, fn() => $registry->getProcessInfo('worker'));
        $this->throws(RuntimeException::class, fn() => $registry->getProcessInfoList());
        $this->throws(LogicException::class, fn() => $registry->registerCurrent('worker', 'worker', 'http'));
        $this->throws(RuntimeException::class, fn() => $reporter->shutdown());
        self::assertTrue($table->set('worker', ['pid' => getmypid()]));
        self::assertFalse($reporter->heartBeat());
        $reporter->shutdown();
        $row = $registry->getProcessInfo('worker');
        self::assertSame(1, $row['generation']);
        self::assertNull($row['lastHeartbeatAt']);
        self::assertNull($row['shutdownAt']);
    }

    public function testRegistrationRejectsSourceChangeWithoutReplacingIdentity(): void
    {
        $table = new ProcessTable(32);
        $source = ['processName' => 'native', 'processGroup' => 'workers', 'custom' => false];
        $table->register('same', getmypid(), $source);
        $before = $table->get('same');
        $source['custom'] = true;
        $this->throws(LogicException::class, fn() => $table->register('same', getmypid() + 1, $source));
        self::assertSame($before, $table->get('same'));
    }

    public function testEmptyAttachmentClosesRegistrationAndCannotBeTakenOver(): void
    {
        $registry = new ProcessRegistry();
        $server = $this->createMock(Server::class);
        $server->expects(self::never())->method('addProcess');
        $registry->attachToServer($server);
        $this->throws(LogicException::class, fn() => $registry->addProcess($this->idle($this->config('a'))));
        $this->throws(LogicException::class, fn() => $registry->attachToServer($server));
        self::assertTrue($registry->registerCurrent('w', 'w', 'g')->heartBeat());
    }

    #[TestWith([PipeType::NONE, false, true])]
    #[TestWith([PipeType::NONE, true, false])]
    #[TestWith([PipeType::DGRAM, true, false])]
    #[TestWith([PipeType::STREAM, true, true])]
    public function testInvalidPipeFailsBeforeBindingAndCanBeCorrected(PipeType $type, bool $redirect, bool $listen): void
    {
        $registry = new ProcessRegistry();
        $first = $this->idle($this->config('orders/0'));
        $registry->addProcess($first);
        $config = $this->config('orders/1')->setPipeType($type)
            ->setRedirectStdinStdout($redirect)->setEnablePipeEvent($listen);
        $process = $this->idle($config);

        $error = $this->throws(InvalidArgumentException::class, fn() => $registry->addProcess($process));
        self::assertStringContainsString('[orders/1]', $error->getMessage());
        self::assertStringContainsString(str_replace("\0", ' ', $process::class), $error->getMessage());
        self::assertStringContainsString(
            $redirect ? 'Redirection requires STREAM without Pipe events.' : 'Pipe events require STREAM or DGRAM.',
            $error->getMessage()
        );
        self::assertSame(['orders/0' => $first], $registry->getProcessList());
        self::assertSame($type, $config->getPipeType());
        self::assertSame($redirect, $config->isRedirectStdinStdout());
        self::assertSame($listen, $config->isEnablePipeEvent());

        $config->setPipeType(PipeType::STREAM)->setEnablePipeEvent(false);
        $registry->addProcess($process);
        self::assertSame($process, $registry->getProcess('orders/1'));
        self::assertInstanceOf(Process::class, $process->getSwooleProcess());
    }

    public function testFirstAttachExceptionClosesRegistration(): void
    {
        $registry = new ProcessRegistry();
        $registry->addProcess($this->idle($this->config('a')));
        $server = $this->createMock(Server::class);
        $failure = new RuntimeException('native attach failure');
        $server->expects(self::once())->method('addProcess')->willThrowException($failure);
        self::assertSame($failure, $this->throws(RuntimeException::class, fn() => $registry->attachToServer($server)));
        $this->throws(LogicException::class, fn() => (new ProcessSupervisor($registry))->start());
        $this->throws(LogicException::class, fn() => $registry->addProcess($this->idle($this->config('c'))));
    }

    public function testAttachStopsOnFalseAndClosesDefinitions(): void
    {
        $r = new ProcessRegistry();
        foreach (['a', 'b', 'c'] as $id) {
            $r->addProcess($this->idle($this->config($id)));
        }
        $server = $this->createMock(Server::class);
        $server->expects(self::exactly(2))->method('addProcess')->willReturn(0, false);
        $failure = $this->throws(RuntimeException::class, fn() => $r->attachToServer($server));
        self::assertStringContainsString('[b]', $failure->getMessage());
        $this->throws(LogicException::class, fn() => $r->attachToServer($server));
        $this->throws(LogicException::class, fn() => $r->addProcess($this->idle($this->config('d'))));
        self::assertTrue($r->registerCurrent('w', 'w', 'g')->heartBeat());
    }

    public function testProcessExceptionCopiesIdentityAndKeepsCause(): void
    {
        $process = $this->idle($this->config('id'));
        $cause = new RuntimeException('boom', 41);
        $error = new ProcessException($process, $cause);
        self::assertSame('id', $error->getProcessId());
        self::assertSame('es-test', $error->getProcessName());
        self::assertSame('test', $error->getProcessGroup());
        self::assertSame($process::class, $error->getProcessClass());
        self::assertSame(getmypid(), $error->getPid());
        self::assertSame($cause, $error->getPrevious());
        self::assertSame(41, $error->getCode());
        self::assertStringContainsString('RuntimeException: boom', $error->getMessage());
    }
}
