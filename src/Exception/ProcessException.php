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

        $identity = "Process [$this->processId]";
        if ($this->processName !== '') {
            $identity .= " [$this->processName]";
        }
        if ($this->processGroup !== '') {
            $identity .= " [$this->processGroup]";
        }
        $code = $previous->getCode();
        // Anonymous class names contain a NUL that truncates native error output.
        $class = str_replace("\0", ' ', $this->processClass);
        parent::__construct(
            "$identity [$class] [PID:$this->pid]\n" . $previous::class . ': ' . $previous->getMessage(),
            is_int($code) ? $code : 0,
            $previous
        );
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
