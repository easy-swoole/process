<?php

declare(strict_types=1);

namespace EasySwoole\Process;

use EasySwoole\Process\Internal\Validation;

class ProcessConfig
{
    private readonly string $processId;
    private string $processName = '';
    private string $processGroup = '';
    private mixed $arg = null;
    private bool $enableCoroutine = true;
    private bool $redirectStdinStdout = false;
    private PipeType $pipeType = PipeType::NONE;
    private bool $enablePipeEvent = false;

    public function __construct(?string $processId = null)
    {
        $processId ??= bin2hex(random_bytes(16));
        Validation::id($processId);
        $this->processId = $processId;
    }

    public function getProcessId(): string
    {
        return $this->processId;
    }

    public function setProcessName(string $name): static
    {
        $this->processName = $name;
        return $this;
    }

    public function getProcessName(): string
    {
        return $this->processName;
    }

    public function setProcessGroup(string $group): static
    {
        $this->processGroup = $group;
        return $this;
    }

    public function getProcessGroup(): string
    {
        return $this->processGroup;
    }

    public function setArg(mixed $arg): static
    {
        $this->arg = $arg;
        return $this;
    }

    public function getArg(): mixed
    {
        return $this->arg;
    }

    public function setEnableCoroutine(bool $enabled): static
    {
        $this->enableCoroutine = $enabled;
        return $this;
    }

    public function isEnableCoroutine(): bool
    {
        return $this->enableCoroutine;
    }

    public function setRedirectStdinStdout(bool $enabled): static
    {
        $this->redirectStdinStdout = $enabled;
        return $this;
    }

    public function isRedirectStdinStdout(): bool
    {
        return $this->redirectStdinStdout;
    }

    public function setPipeType(PipeType $type): static
    {
        $this->pipeType = $type;
        return $this;
    }

    public function getPipeType(): PipeType
    {
        return $this->pipeType;
    }

    public function setEnablePipeEvent(bool $enabled): static
    {
        $this->enablePipeEvent = $enabled;
        return $this;
    }

    public function isEnablePipeEvent(): bool
    {
        return $this->enablePipeEvent;
    }
}
