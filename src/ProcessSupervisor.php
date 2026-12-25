<?php

declare(strict_types=1);

namespace EasySwoole\Process;

use Closure;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Process;
use Throwable;

class ProcessSupervisor
{
    private const RESTART = 'restart';
    private const STOP = 'stop';
    private const KILL = 'kill';

    private ?int $ownerPid = null;
    private bool $closing = false;
    private ?Closure $exitCallback = null;
    private ?string $deciding = null;

    /** @var array<array-key, array{pid:int, intent:?string}> */
    private array $children = [];

    /** @var array<int, string> */
    private array $keys = [];

    public function __construct(private readonly ProcessRegistry $registry)
    {
    }

    public function getRegistry(): ProcessRegistry
    {
        return $this->registry;
    }

    /** @param null|callable(AbstractProcess, int, int, int): bool $callback */
    public function onProcessExit(?callable $callback): self
    {
        $this->exitCallback = $callback === null ? null : Closure::fromCallable($callback);
        return $this;
    }

    public function start(): void
    {
        $this->checkEnvironment();
        $definitions = $this->registry->getProcessList();
        if (!$definitions) {
            throw new LogicException('Cannot supervise an empty registry.');
        }
        $this->registry->closeRegistration();
        $this->ownerPid = getmypid();
        foreach ($definitions as $processId => $definition) {
            $this->launch((string) $processId, $definition);
        }
    }

    public function wait(bool $blocking = true): bool
    {
        $this->requireOwner();
        if ($this->deciding !== null) {
            throw new LogicException('Cannot re-enter wait() from an exit callback.');
        }
        while ($this->children) {
            $exit = Process::wait($blocking);
            if ($exit === false) {
                return false;
            }
            $pid = $exit['pid'];
            // waitpid(-1) has already consumed this result, even for an unrelated PID.
            if (!isset($this->keys[$pid])) {
                continue;
            }

            $id = $this->keys[$pid];
            $intent = $this->children[$id]['intent'];
            unset($this->keys[$pid], $this->children[$id]);

            $this->deciding = $id;
            try {
                $restart = $this->exitCallback !== null && ($this->exitCallback)(
                    $this->definition($id), $pid, $exit['code'], $exit['signal']
                ) === true;
            } finally {
                $this->deciding = null;
            }
            if (!$this->closing && ($intent === self::RESTART || ($intent === null && $restart))) {
                $this->startProcess($id);
            }
            return true;
        }
        return false;
    }

    public function hasChildren(): bool
    {
        if ($this->ownerPid === null) {
            return false;
        }
        $this->requireOwner();
        return (bool) $this->children;
    }

    public function run(): void
    {
        $this->start();
        while ($this->children) {
            if (!$this->wait()) {
                throw new RuntimeException('Blocking wait returned no result with children still pending.');
            }
        }
    }

    public function startProcess(string $processId): int
    {
        $this->requireOwner();
        $process = $this->definition($processId);
        if ($this->closing || $this->deciding === $processId || isset($this->children[$processId])) {
            throw new LogicException("Cannot start [$processId] during shutdown, execution or exit handling.");
        }
        return $this->launch($processId, $process);
    }

    public function stop(string $processId): bool
    {
        return $this->request($processId, self::STOP);
    }

    public function kill(string $processId): bool
    {
        return $this->request($processId, self::KILL);
    }

    public function restart(string $processId): bool
    {
        return $this->request($processId, self::RESTART);
    }

    public function shutdown(): void
    {
        $this->requireOwner();
        $this->closing = true;
        $failure = null;
        foreach (array_keys($this->children) as $id) {
            try {
                $this->stop((string) $id);
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function launch(string $processId, AbstractProcess $process): int
    {
        $handle = $process->getSwooleProcess();
        $this->checkEnvironment();
        $pid = $handle->start();
        if (!is_int($pid) || $pid <= 0) {
            throw new RuntimeException("Process::start() failed for [$processId] [" . $process::class . '].');
        }
        $this->children[$processId] = ['pid' => $pid, 'intent' => null];
        $this->keys[$pid] = $processId;
        return $pid;
    }

    private function request(string $id, string $intent): bool
    {
        $this->requireOwner();
        if (!isset($this->children[$id])) {
            return false;
        }
        $current = $this->children[$id]['intent'];
        if ($intent === self::RESTART && ($this->closing || $current === self::STOP || $current === self::KILL)) {
            return false;
        }
        if ($intent === $current || $current === self::KILL) {
            return true;
        }

        // A pending restart already sent SIGTERM. Cancelling it needs no second signal.
        if ($current === null || $intent === self::KILL) {
            $pid = $this->children[$id]['pid'];
            $signal = $intent === self::KILL ? SIGKILL : SIGTERM;
            if (!Process::kill($pid, $signal)) {
                $process = $this->definition($id);
                throw new RuntimeException("Failed to send signal $signal to [$id] [" . $process::class . "] PID $pid.");
            }
        }
        $this->children[$id]['intent'] = $intent;
        return true;
    }

    private function definition(string $id): AbstractProcess
    {
        return $this->registry->getProcess($id) ?? throw new InvalidArgumentException("Unknown process [$id].");
    }

    private function requireOwner(): void
    {
        if ($this->ownerPid !== getmypid()) {
            throw new LogicException('Only the supervising parent can perform this operation.');
        }
    }

    private function checkEnvironment(): void
    {
        if (PHP_SAPI !== 'cli' || Coroutine::getCid() >= 0) {
            throw new LogicException('Start supervised processes from CLI outside a coroutine.');
        }
        // swoole_fork() treats an active async thread pool as a fatal error.
        if ((Coroutine::stats()['aio_worker_num'] ?? 0) > 0) {
            throw new LogicException('Cannot fork while the parent has active Swoole async threads.');
        }
    }
}
