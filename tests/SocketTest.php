<?php

declare(strict_types=1);

namespace EasySwoole\Process\Tests;

use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessSupervisor;
use EasySwoole\Process\Socket\AbstractSocketProcess;
use EasySwoole\Process\Socket\AbstractTcpProcess;
use EasySwoole\Process\Socket\AbstractUnixProcess;
use EasySwoole\Process\Socket\TcpProcessConfig;
use EasySwoole\Process\Socket\UnixProcessConfig;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Atomic;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;
use Throwable;

final class SocketTest extends ProcessTestCase
{
    #[TestWith([SOCKET_EMFILE])]
    #[TestWith([SOCKET_ENFILE])]
    #[TestWith([SOCKET_ENOBUFS])]
    #[TestWith([SOCKET_ENOMEM])]
    public function testAcceptRetriesTransientErrorsButReportsResourceFailure(int $error): void
    {
        $reported = new Atomic();
        $process = new class($this->config('accept')->setArg([$error, $reported])) extends AbstractSocketProcess {
            protected function run(mixed $arg): void
            {
                $server = new class(AF_INET, SOCK_STREAM) extends Socket {
                    public array $errors;

                    public function accept(float $timeout = 0): Socket|false
                    {
                        $this->errCode = array_shift($this->errors) ?? throw new LogicException('Unexpected retry.');
                        return false;
                    }
                };
                $server->errors = [SOCKET_EINTR, SOCKET_EAGAIN, SOCKET_ECONNABORTED, SOCKET_ETIMEDOUT, $arg[0]];
                $server->bind('127.0.0.1', 0);
                $this->listen($server, 16, false);
            }

            protected function onAccept(Socket $client): void
            {
            }

            protected function onException(Throwable $throwable): void
            {
                if ($throwable instanceof RuntimeException) {
                    $this->getConfig()->getArg()[1]->set($throwable->getCode());
                }
            }
        };
        $this->reap($process->getSwooleProcess()->start());
        self::assertSame($error, $reported->get());
    }

    public function testTcpDispatchAndShutdown(): void
    {
        foreach (['127.0.0.1', '::1'] as $host) {
            $port = new Atomic();
            $errors = new Atomic();
            $reuse = new Atomic();
            $config = (new TcpProcessConfig($host, 0, 'tcp'))->setProcessName('tcp')
                ->setProcessGroup('socket')->setArg([$port, $errors, $reuse])->setAsyncCallback($host === '::1');
            if ($host === '::1') {
                $config->setReusePort(false);
            }
            $server = new class($config) extends AbstractTcpProcess {
                private int $listener;

                public function socket(): Socket
                {
                    return $this->getSocketServer();
                }

                protected function onListenReady(): void
                {
                    $this->listener = Coroutine::getCid();
                    [$port, , $reuse] = $this->getConfig()->getArg();
                    $socket = $this->getSocketServer();
                    $option = $socket->getOption(SOL_SOCKET, SO_REUSEPORT);
                    $reuse->set($option === false ? 2 : (int) (bool) $option);
                    $port->set($socket->getsockname()['port']);
                }

                protected function onAccept(Socket $client): void
                {
                    $client->send(Coroutine::getCid() === $this->listener ? 'serial' : 'async');
                    $client->close();
                    if ($this->getConfig()->isAsyncCallback()) {
                        Coroutine::sleep(0.001);
                        throw new RuntimeException('accept');
                    }
                }

                protected function onException(Throwable $throwable): void
                {
                    $this->getConfig()->getArg()[1]->add(match ($throwable->getMessage()) {
                        'accept' => 1,
                        default => 100,
                    });
                }
            };
            self::assertInstanceOf(AbstractSocketProcess::class, $server);
            $this->throws(LogicException::class, fn() => $server->socket());
            $s = new ProcessSupervisor((new ProcessRegistry())->addProcess($server));
            $s->start();
            try {
                $this->eventually(fn() => $port->get() !== 0);
                self::assertSame($host === '::1' ? 0 : 1, $reuse->get());
                $address = $host === '::1' ? '[::1]' : $host;
                for ($i = 0; $i < 2; ++$i) {
                    $response = $this->receive("tcp://$address:" . $port->get());
                    self::assertSame($config->isAsyncCallback() ? 'async' : 'serial', $response);
                }
                $expected = $config->isAsyncCallback() ? 2 : 0;
                $this->eventually(fn() => $errors->get() === $expected);
                $s->shutdown();
                $this->eventually(fn() => $s->wait(false));
                self::assertSame($expected, $errors->get());
                self::assertSame(0, $config->getPort());
                self::assertNotNull($s->getRegistry()->getProcessInfo('tcp')['shutdownAt']);
            } finally {
                $this->finish($s);
            }
        }
    }

    public function testSynchronousSocketFailureReachesHookOnlyAfterRunUnwinds(): void
    {
        foreach (['ready', 'accept'] as $phase) {
            $port = new Atomic();
            $calls = new Atomic();
            $config = (new TcpProcessConfig('127.0.0.1', 0, 'tcp'))->setProcessName('sync')
                ->setProcessGroup('socket')->setAsyncCallback(false)->setArg([$phase, $port, $calls]);
            $server = new class($config) extends AbstractTcpProcess {
                private bool $leftRun = false;
                private Throwable $failure;

                protected function run(mixed $arg): void
                {
                    $this->failure = new RuntimeException($arg[0]);
                    try {
                        parent::run($arg);
                    } finally {
                        $this->leftRun = true;
                    }
                }

                protected function onListenReady(): void
                {
                    [$phase, $port] = $this->getConfig()->getArg();
                    if ($phase === 'ready') {
                        throw $this->failure;
                    }
                    $port->set($this->getSocketServer()->getsockname()['port']);
                }

                protected function onAccept(Socket $client): void
                {
                    $client->close();
                    throw $this->failure;
                }

                protected function onException(Throwable $throwable): void
                {
                    $calls = $this->getConfig()->getArg()[2];
                    $calls->add($this->leftRun && $throwable === $this->failure ? 1 : 100);
                }
            };
            $s = new ProcessSupervisor((new ProcessRegistry())->addProcess($server));
            $s->start();
            try {
                if ($phase === 'accept') {
                    $this->eventually(fn() => $port->get() > 0);
                    $this->receive('tcp://127.0.0.1:' . $port->get());
                }
                $this->eventually(fn() => $calls->get() > 0);
                self::assertSame(1, $calls->get(), $phase);
                self::assertFalse($s->wait(false));
                $s->shutdown();
                $this->eventually(fn() => $s->wait(false));
                self::assertSame(1, $calls->get());
            } finally {
                $this->finish($s);
            }
        }
    }

    public function testShutdownWhileListenerHooksAreSuspended(): void
    {
        foreach (['ready', 'accept'] as $phase) {
            $state = new Atomic();
            $config = (new TcpProcessConfig('127.0.0.1', 0, 'tcp'))->setProcessName('suspended')
                ->setProcessGroup('socket')->setAsyncCallback(false)->setArg([$phase, $state]);
            $server = new class($config) extends AbstractTcpProcess {
                protected function onListenReady(): void
                {
                    [$phase, $state] = $this->getConfig()->getArg();
                    $state->set($this->getSocketServer()->getsockname()['port']);
                    if ($phase === 'ready') {
                        $this->pause();
                    }
                }

                protected function onAccept(Socket $client): void
                {
                    $client->send('accepted');
                    $client->close();
                    $this->pause();
                }

                private function pause(): void
                {
                    $state = $this->getConfig()->getArg()[1];
                    while ($state->get() !== 0) {
                        Coroutine::sleep(0.005);
                    }
                    try {
                        $this->getSocketServer();
                    } catch (LogicException) {
                        $state->set(1);
                    }
                }

                protected function onShutDown(): void
                {
                    parent::onShutDown();
                    $this->getConfig()->getArg()[1]->set(0);
                }
            };
            $s = new ProcessSupervisor((new ProcessRegistry())->addProcess($server));
            $s->start();
            try {
                $this->eventually(fn() => $state->get() > 0);
                if ($phase === 'accept') {
                    self::assertSame('accepted', $this->receive('tcp://127.0.0.1:' . $state->get()));
                }
                $s->shutdown();
                $this->eventually(fn() => $s->wait(false));
                self::assertSame(1, $state->get());
            } finally {
                $this->finish($s);
            }
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUnixRestartReplacesStaleSocket(bool $asyncCallback): void
    {
        $dir = $this->directory();
        $path = "$dir/service.sock";
        $ready = new Atomic();
        $config = (new UnixProcessConfig($path, 'unix'))->setProcessName('local')
            ->setProcessGroup('socket')->setArg($ready)->setAsyncCallback($asyncCallback);
        $server = new class($config) extends AbstractUnixProcess {
            private int $listener;

            protected function onListenReady(): void
            {
                $this->listener = Coroutine::getCid();
                $this->getConfig()->getArg()->add();
            }

            protected function onAccept(Socket $client): void
            {
                $client->send(Coroutine::getCid() === $this->listener ? 'serial' : 'async');
                $client->close();
            }
        };
        self::assertInstanceOf(AbstractSocketProcess::class, $server);
        $s = new ProcessSupervisor((new ProcessRegistry())->addProcess($server));
        try {
            $s->start();
            $this->eventually(fn() => $ready->get() === 1);
            $s->kill('unix');
            $this->eventually(fn() => $s->wait(false));
            self::assertSame('socket', filetype($path));
            $s->startProcess('unix');
            $this->eventually(fn() => $ready->get() === 2);
            self::assertSame($asyncCallback ? 'async' : 'serial', $this->receive("unix://$path"));
            $s->shutdown();
            $this->eventually(fn() => $s->wait(false));
            clearstatcache(true, $path);
            self::assertFileDoesNotExist($path);
        } finally {
            $this->finish($s);
            if (file_exists($path)) {
                unlink($path);
            }
            rmdir($dir);
        }
    }

    public function testUnixRejectsNonSocketsIncludingBrokenLinks(): void
    {
        $dir = $this->directory();
        file_put_contents("$dir/file", 'keep');
        symlink("$dir/file", "$dir/link");
        symlink("$dir/no-file", "$dir/broken");
        try {
            foreach ([$dir, "$dir/file", "$dir/link", "$dir/broken"] as $path) {
                $errors = new Atomic();
                $config = (new UnixProcessConfig($path))->setArg($errors);
                $server = new class($config) extends AbstractUnixProcess {
                    protected function onAccept(Socket $client): void
                    {
                    }

                    protected function onException(Throwable $throwable): void
                    {
                        if (str_contains($throwable->getMessage(), 'non-socket')) {
                            $this->getConfig()->getArg()->add();
                        }
                    }
                };
                $this->reap($server->getSwooleProcess()->start());
                self::assertSame(1, $errors->get());
            }
            self::assertSame('keep', file_get_contents("$dir/file"));
            self::assertTrue(is_link("$dir/link"));
            self::assertTrue(is_link("$dir/broken"));
        } finally {
            unlink("$dir/file");
            unlink("$dir/link");
            unlink("$dir/broken");
            rmdir($dir);
        }
    }

    private function directory(): string
    {
        $directory = sys_get_temp_dir() . '/esp-' . bin2hex(random_bytes(4));
        mkdir($directory, 0700);
        return $directory;
    }

    private function receive(string $address): string
    {
        $client = stream_socket_client($address, timeout: 2);
        self::assertIsResource($client);
        stream_set_timeout($client, 2);
        try {
            return stream_get_contents($client);
        } finally {
            fclose($client);
        }
    }
}
