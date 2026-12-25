<?php

declare(strict_types=1);

namespace EasySwoole\Process;

use EasySwoole\Process\Exception\ProcessException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Swoole\Event;
use Swoole\Process;
use Swoole\Timer;
use Throwable;

abstract class AbstractProcess
{
    private ?Process $process = null;
    private ?ProcessRegistry $registry = null;
    private ?ProcessReporter $reporter = null;
    private ?int $heartbeatTimer = null;
    private bool $listening = false;
    private bool $cleaned = false;

    public function __construct(private readonly ProcessConfig $config)
    {
    }

    public function getConfig(): ProcessConfig
    {
        return $this->config;
    }

    public function getSwooleProcess(): Process
    {
        if ($this->process === null) {
            if ($this->registry === null) {
                $this->validatePipeConfig();
            }
            $this->process = new Process(
                $this->enter(...),
                $this->config->isRedirectStdinStdout(),
                $this->config->getPipeType()->value,
                $this->config->isEnableCoroutine()
            );
        }
        return $this->process;
    }

    /** @internal */
    final public function bindRegistry(ProcessRegistry $registry): void
    {
        if ($this->registry !== null) {
            throw new LogicException('Process [' . $this->config->getProcessId() . '] is already bound.');
        }
        if ($this->process === null) {
            $this->validatePipeConfig();
        }
        $this->registry = $registry;
    }

    abstract protected function run(mixed $arg): void;

    protected function onPipeReadable(Process $process): void
    {
    }

    protected function onShutDown(): void
    {
    }

    protected function onException(Throwable $throwable): void
    {
        throw $throwable;
    }

    // 注册和首次取句柄可以交换顺序。先执行的一方校验配置，此后调用方不得再修改。
    private function validatePipeConfig(): void
    {
        $type = $this->config->getPipeType();
        $redirect = $this->config->isRedirectStdinStdout();
        $listen = $this->config->isEnablePipeEvent();
        $error = match (true) {
            $redirect && ($type !== PipeType::STREAM || $listen) => 'Redirection requires STREAM without Pipe events.',
            $listen && $type === PipeType::NONE => 'Pipe events require STREAM or DGRAM.',
            default => null,
        };
        if ($error !== null) {
            $id = $this->config->getProcessId();
            $class = str_replace("\0", ' ', $this::class);
            throw new InvalidArgumentException("Process [$id] [$class] $error");
        }
    }

    private function enter(Process $process): void
    {
        try {
            if ($this->registry !== null) {
                $this->reporter = $this->registry->registerProcess($this);
                if ($this->reporter->heartBeat()) {
                    $timer = Timer::tick(ProcessReporter::HEARTBEAT_INTERVAL_MS, $this->heartbeatTick(...));
                    if ($timer === false) {
                        throw new RuntimeException('Failed to create heartbeat timer.');
                    }
                    $this->heartbeatTimer = $timer;
                }
            }

            if (!Process::signal(SIGTERM, $this->cleanup(...))) {
                throw new RuntimeException('Failed to register SIGTERM handler.');
            }
            register_shutdown_function($this->cleanup(...));
            if (!$this->cleaned && $this->config->isEnablePipeEvent()) {
                $fd = Event::add($process, function () use ($process): void {
                    try {
                        $this->onPipeReadable($process);
                    } catch (Throwable $error) {
                        $this->dispatchException($error);
                    }
                });
                if ($fd === false) {
                    throw new RuntimeException('Failed to watch process pipe.');
                }
                $this->listening = true;
            }
            if ($this->config->getProcessName() !== '') {
                cli_set_process_title($this->config->getProcessName());
            }
        } catch (Throwable $error) {
            try {
                $this->dispatchException($error);
            } finally {
                $this->cleanup();
            }
            return;
        }

        if (!$this->cleaned) {
            try {
                $this->run($this->config->getArg());
            } catch (Throwable $error) {
                $this->dispatchException($error);
            }
        }
        if (!$this->config->isEnableCoroutine()) {
            Event::wait();
        }
    }

    private function heartbeatTick(int $timerId): void
    {
        try {
            if (!$this->reporter->heartBeat()) {
                Timer::clear($timerId);
                $this->heartbeatTimer = null;
            }
        } catch (Throwable $error) {
            $this->dispatchException($error);
        }
    }

    /** @internal Shared by the process entry and the socket callback boundaries. */
    final protected function dispatchException(Throwable $throwable): void
    {
        try {
            $this->onException($throwable);
        } catch (Throwable $error) {
            throw $error instanceof ProcessException ? $error : new ProcessException($this, $error);
        }
    }

    private function cleanup(): void
    {
        // run() 内再次 fork 会继承 PHP shutdown 回调和原进程的句柄。
        // 只有句柄所属进程才能释放自身资源并通知业务停机。
        if ($this->cleaned || $this->process?->pid !== getmypid()) {
            return;
        }
        $this->cleaned = true;
        try {
            try {
                if ($this->heartbeatTimer !== null) {
                    Timer::clear($this->heartbeatTimer);
                }
            } finally {
                if ($this->listening && Event::isset($this->process, SWOOLE_EVENT_READ)) {
                    Event::del($this->process);
                }
            }
        } catch (Throwable $error) {
            $this->dispatchException($error);
        } finally {
            $this->notifyShutdown();
        }
    }

    private function notifyShutdown(): void
    {
        try {
            $this->reporter?->shutdown();
        } catch (Throwable $error) {
            $this->dispatchException($error);
        } finally {
            try {
                $this->onShutDown();
            } catch (Throwable $error) {
                $this->dispatchException($error);
            }
        }
    }
}
