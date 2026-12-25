<?php

declare(strict_types=1);

namespace EasySwoole\Process\Socket;

use EasySwoole\Process\ProcessConfig;

class UnixProcessConfig extends ProcessConfig
{
    private int $backlog = 2048;
    private bool $asyncCallback = true;

    public function __construct(private readonly string $socketFile, ?string $processId = null)
    {
        parent::__construct($processId);
    }

    public function getSocketFile(): string
    {
        return $this->socketFile;
    }

    public function setBacklog(int $backlog): static
    {
        $this->backlog = $backlog;
        return $this;
    }

    public function getBacklog(): int
    {
        return $this->backlog;
    }

    public function setAsyncCallback(bool $enabled): static
    {
        $this->asyncCallback = $enabled;
        return $this;
    }

    public function isAsyncCallback(): bool
    {
        return $this->asyncCallback;
    }
}
