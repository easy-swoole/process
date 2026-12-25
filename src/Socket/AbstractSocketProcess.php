<?php

declare(strict_types=1);

namespace EasySwoole\Process\Socket;

use EasySwoole\Process\AbstractProcess;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;
use Throwable;

/** @internal TCP 和 Unix 进程的公共实现，业务请继承 AbstractTcpProcess 或 AbstractUnixProcess。 */
abstract class AbstractSocketProcess extends AbstractProcess
{
    private ?Socket $socketServer = null;

    protected function getSocketServer(): ?Socket
    {
        return $this->socketServer;
    }

    protected function onListenReady(): void
    {
    }

    abstract protected function onAccept(Socket $client): void;

    protected function onShutDown(): void
    {
        $this->closeSocketServer();
    }

    protected function closeSocketServer(): void
    {
        $server = $this->socketServer;
        $this->socketServer = null;
        $server?->close();
    }

    protected function listen(Socket $server, int $backlog): void
    {
        if (!$server->listen($backlog)) {
            throw $this->socketError('listen', $server);
        }
        $this->socketServer = $server;
        $this->onListenReady();
    }

    /** @internal */
    final protected function invokeRun(): bool
    {
        if (!parent::invokeRun()) {
            return false;
        }
        if ($this->socketServer !== null) {
            /** @var TcpProcessConfig|UnixProcessConfig $config */
            $config = $this->getConfig();
            $this->acceptLoop($config->isAsyncCallback());
        }
        return true;
    }

    protected function acceptLoop(bool $asyncCallback): void
    {
        while (($server = $this->socketServer) !== null) {
            try {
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
                        default:
                            throw $this->socketError('accept', $server);
                    }
                }
                if ($asyncCallback && Coroutine::create($this->handleConnection(...), $client) === false) {
                    throw new RuntimeException('Failed to create a connection coroutine.');
                }
            } catch (Throwable $error) {
                $this->dispatchException($error);
                return;
            }

            // 串行连接也有自己的异常入口，避免上面的 catch 再次分发钩子重抛的异常。
            if (!$asyncCallback) {
                $this->handleConnection($client);
            }
            // 避免监听协程在等待下一次 accept() 时仍持有上一连接的引用。
            unset($client);
        }
    }

    protected function handleConnection(Socket $client): void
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
