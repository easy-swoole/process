<?php

declare(strict_types=1);

namespace EasySwoole\Process\Exception;

use EasySwoole\Process\AbstractProcess;
use RuntimeException;
use Throwable;

class ProcessException extends RuntimeException
{
    private readonly string $processId;
    private readonly string $processName;
    private readonly string $processGroup;
    private readonly string $processClass;
    private readonly int $pid;

    public function __construct(AbstractProcess $process, Throwable $previous)
    {
        $config = $process->getConfig();
        $this->processId = $config->getProcessId();
        $this->processName = $config->getProcessName();
        $this->processGroup = $config->getProcessGroup();
        $this->processClass = $process::class;
        $this->pid = getmypid();

        $identity = "Process [ID:$this->processId] [Name:$this->processName] [Group:$this->processGroup]";
        $class = get_debug_type($process);
        $exception = get_debug_type($previous);
        parent::__construct(
            message: "$identity [$class] [PID:$this->pid]\n$exception: " . $previous->getMessage(),
            previous: $previous
        );
        // Exception 的构造器只接受整数，原始错误码也可能是字符串（如 SQLSTATE）。
        $this->code = $previous->getCode();
    }

    public function getProcessId(): string
    {
        return $this->processId;
    }

    public function getProcessName(): string
    {
        return $this->processName;
    }

    public function getProcessGroup(): string
    {
        return $this->processGroup;
    }

    public function getProcessClass(): string
    {
        return $this->processClass;
    }

    public function getPid(): int
    {
        return $this->pid;
    }
}
