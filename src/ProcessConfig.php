<?php

declare(strict_types=1);

namespace EasySwoole\Process;

use EasySwoole\Process\Internal\Validation;
use InvalidArgumentException;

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
        if (strlen($name) > Validation::NAME_BYTES) {
            throw new InvalidArgumentException('processName exceeds 256 bytes.');
        }
        $this->processName = $name;
        return $this;
    }

    public function getProcessName(): string
    {
        return $this->processName;
    }

    public function setProcessGroup(string $group): static
    {
        if (strlen($group) > Validation::GROUP_BYTES) {
            throw new InvalidArgumentException('processGroup exceeds 128 bytes.');
        }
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
        self::validatePipe($this->pipeType, $enabled, $this->enablePipeEvent);
        $this->redirectStdinStdout = $enabled;
        return $this;
    }

    public function isRedirectStdinStdout(): bool
    {
        return $this->redirectStdinStdout;
    }

    public function setPipeType(PipeType $type): static
    {
        self::validatePipe($type, $this->redirectStdinStdout, $this->enablePipeEvent);
        $this->pipeType = $type;
        return $this;
    }

    public function getPipeType(): PipeType
    {
        return $this->pipeType;
    }

    public function setEnablePipeEvent(bool $enabled): static
    {
        self::validatePipe($this->pipeType, $this->redirectStdinStdout, $enabled);
        $this->enablePipeEvent = $enabled;
        return $this;
    }

    public function isEnablePipeEvent(): bool
    {
        return $this->enablePipeEvent;
    }

    private static function validatePipe(PipeType $type, bool $redirect, bool $listen): void
    {
        if ($redirect && ($type !== PipeType::STREAM || $listen)) {
            throw new InvalidArgumentException('Redirection requires STREAM without Pipe events.');
        }
        if ($listen && $type === PipeType::NONE) {
            throw new InvalidArgumentException('Pipe events require STREAM or DGRAM.');
        }
    }
}
