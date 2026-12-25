<?php

declare(strict_types=1);

namespace EasySwoole\Process\Socket;

use RuntimeException;
use Swoole\Coroutine\Socket;

abstract class AbstractUnixProcess extends AbstractSocketProcess
{
    public function __construct(UnixProcessConfig $config)
    {
        parent::__construct($config);
    }

    public function getConfig(): UnixProcessConfig
    {
        return parent::getConfig();
    }

    protected function createSocket(): Socket
    {
        return new Socket(AF_UNIX, SOCK_STREAM);
    }

    protected function run(mixed $arg): void
    {
        $config = $this->getConfig();
        $path = $config->getSocketFile();
        clearstatcache(true, $path);
        if (is_link($path) || file_exists($path)) {
            if (filetype($path) !== 'socket') {
                throw new RuntimeException("Refusing to replace non-socket path [$path].");
            }
            if (!unlink($path)) {
                throw new RuntimeException("Failed to remove stale socket [$path].");
            }
        }

        $server = $this->createSocket();
        if (!$server->bind($path)) {
            throw $this->socketError('bind', $server);
        }
        $this->listen($server, $config->getBacklog());
    }
}
