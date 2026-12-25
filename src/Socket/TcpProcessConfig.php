<?php

declare(strict_types=1);

namespace EasySwoole\Process\Socket;

use EasySwoole\Process\ProcessConfig;
use InvalidArgumentException;

class TcpProcessConfig extends ProcessConfig
{
    private int $backlog = 2048;
    private bool $asyncCallback = true;
    private bool $reusePort = true;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        ?string $processId = null
    ) {
        parent::__construct($processId);
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function setReusePort(bool $enabled): static
    {
        $this->reusePort = $enabled;
        return $this;
    }

    public function isReusePort(): bool
    {
        return $this->reusePort;
    }

    public function setEnableCoroutine(bool $enabled): static
    {
        if (!$enabled) {
            throw new InvalidArgumentException('Socket processes require coroutines.');
        }
        return parent::setEnableCoroutine(true);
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
