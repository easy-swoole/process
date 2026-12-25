<?php

declare(strict_types=1);

namespace EasySwoole\Process\Socket;

use EasySwoole\Process\AbstractProcess;
use LogicException;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;
use Throwable;

abstract class AbstractSocketProcess extends AbstractProcess
{
    private ?Socket $socketServer = null;

    protected function getSocketServer(): Socket
    {
        return $this->socketServer ?? throw new LogicException('The process is not listening.');
    }

    protected function onListenReady(): void
    {
    }

    abstract protected function onAccept(Socket $client): void;

    protected function onShutDown(): void
    {
        $server = $this->socketServer;
        $this->socketServer = null;
        $server?->close();
    }

    protected function listen(Socket $server, int $backlog, bool $asyncCallback): void
    {
        if (!$server->listen($backlog)) {
            throw $this->socketError('listen', $server);
        }
        $this->socketServer = $server;
        $this->onListenReady();

        while ($this->socketServer !== null) {
            $client = $server->accept();
            if ($client === false) {
                if ($this->socketServer === null) {
                    return;
                }
                switch ($server->errCode) {
                    case SOCKET_EINTR:
                    case SOCKET_EAGAIN:
                    case SOCKET_ECONNABORTED:
                    case SOCKET_ETIMEDOUT:
                        continue 2;
                    case SOCKET_EMFILE:
                    case SOCKET_ENFILE:
                    case SOCKET_ENOBUFS:
                    case SOCKET_ENOMEM:
                        Coroutine::sleep(0.1);
                        continue 2;
                    default:
                        throw $this->socketError('accept', $server);
                }
            }

            if (!$asyncCallback) {
                $this->onAccept($client);
            } elseif (Coroutine::create($this->acceptInCoroutine(...), $client) === false) {
                throw new RuntimeException('Failed to create a connection coroutine.');
            }
            unset($client);
        }
    }

    // 只有独立连接协程需要在这里捕获异常，串行回调的异常会传播至 run() 外层。
    private function acceptInCoroutine(Socket $client): void
    {
        try {
            $this->onAccept($client);
        } catch (Throwable $error) {
            $this->dispatchException($error);
        }
    }

    /** @internal */
    protected function socketError(string $operation, Socket $socket): RuntimeException
    {
        return new RuntimeException("Socket $operation failed: $socket->errMsg", $socket->errCode);
    }
}
