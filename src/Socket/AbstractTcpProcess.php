<?php

declare(strict_types=1);

namespace EasySwoole\Process\Socket;

use Swoole\Coroutine\Socket;

abstract class AbstractTcpProcess extends AbstractSocketProcess
{
    public function __construct(TcpProcessConfig $config)
    {
        parent::__construct($config);
    }

    public function getConfig(): TcpProcessConfig
    {
        return parent::getConfig();
    }

    protected function createSocket(): Socket
    {
        $config = $this->getConfig();
        $family = str_contains($config->getHost(), ':') ? AF_INET6 : AF_INET;
        $server = new Socket($family, SOCK_STREAM);
        if ($config->isReusePort() && !$server->setOption(SOL_SOCKET, SO_REUSEPORT, 1)) {
            throw $this->socketError('SO_REUSEPORT', $server);
        }
        return $server;
    }

    protected function run(mixed $arg): void
    {
        $config = $this->getConfig();
        $server = $this->createSocket();
        if (!$server->bind($config->getHost(), $config->getPort())) {
            throw $this->socketError('bind', $server);
        }
        $this->listen($server, $config->getBacklog());
    }
}
