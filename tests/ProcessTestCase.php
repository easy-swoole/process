<?php

declare(strict_types=1);

namespace EasySwoole\Process\Tests;

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\Internal\ProcessTable;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessSupervisor;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Swoole\Process;
use Swoole\Table;
use Throwable;

abstract class ProcessTestCase extends TestCase
{
    protected function config(string $id): ProcessConfig
    {
        return (new ProcessConfig($id))->setProcessName('es-test')->setProcessGroup('test');
    }

    protected function idle(ProcessConfig $config): AbstractProcess
    {
        return new class($config) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
            }
        };
    }

    /** @param class-string<Throwable> $type */
    protected function throws(string $type, callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $error) {
            self::assertInstanceOf($type, $error);
            return $error;
        }
        self::fail("Expected $type.");
    }

    /** Used only to inject faults into the shared row in tests. */
    protected function rawTable(ProcessRegistry $registry): Table
    {
        $table = (new ReflectionProperty(ProcessRegistry::class, 'table'))->getValue($registry);
        return (new ReflectionProperty(ProcessTable::class, 'table'))->getValue($table);
    }

    protected function eventually(callable $condition): void
    {
        $deadline = hrtime(true) + 3_000_000_000;
        do {
            $ready = $condition();
            if ($ready) {
                break;
            }
            usleep(5000);
        } while (hrtime(true) < $deadline);
        self::assertTrue($ready, 'Timed out waiting for child.');
    }

    protected function finish(ProcessSupervisor $supervisor): void
    {
        if ($supervisor->hasChildren()) {
            foreach ($supervisor->getRegistry()->getProcessList() as $id => $process) {
                $supervisor->kill((string) $id);
            }
            $supervisor->onProcessExit(null);
            while ($supervisor->wait()) {
            }
        }
    }

    protected function reap(int $pid): array
    {
        $exit = false;
        try {
            $this->eventually(static function () use (&$exit): bool {
                $exit = Process::wait(false);
                return $exit !== false;
            });
        } finally {
            if (!$exit) {
                Process::kill($pid, SIGKILL);
                Process::wait();
            }
        }
        self::assertSame($pid, $exit['pid']);
        return $exit;
    }
}
