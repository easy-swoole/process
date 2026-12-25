<?php

declare(strict_types=1);

namespace EasySwoole\Process;

use EasySwoole\Process\Internal\ProcessRegistration;
use EasySwoole\Process\Internal\ProcessSource;
use EasySwoole\Process\Internal\ProcessTable;
use EasySwoole\Process\Internal\Validation;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Swoole\Server;

class ProcessRegistry
{
    private readonly ProcessTable $table;
    private bool $registrationClosed = false;

    /** @var array<array-key, AbstractProcess> */
    private array $processes = [];

    /** @var array<array-key, int> PID of each successful registration in this fork. */
    private array $registered = [];

    public function __construct(int $processCapacity = 2048)
    {
        if ($processCapacity <= 0) {
            throw new InvalidArgumentException('processCapacity must be positive.');
        }
        $this->table = new ProcessTable($processCapacity);
    }

    public function addProcess(AbstractProcess $process): self
    {
        $this->requireOpen();
        $config = $process->getConfig();
        $id = $config->getProcessId();
        Validation::nameAndGroup($id, $config->getProcessName(), $config->getProcessGroup());
        if (isset($this->processes[$id]) || $this->table->exists($id)) {
            throw new LogicException("Process [$id] is already registered.");
        }
        $process->bindRegistry($this);
        $this->processes[$id] = $process;
        return $this;
    }

    public function getProcess(string $processId): ?AbstractProcess
    {
        return $this->processes[$processId] ?? null;
    }

    /** @return array<array-key, AbstractProcess> */
    public function getProcessList(): array
    {
        return $this->processes;
    }

    public function attachToServer(Server $server): void
    {
        $this->closeRegistration();
        foreach ($this->processes as $id => $process) {
            if ($server->addProcess($process->getSwooleProcess()) === false) {
                $class = get_debug_type($process);
                throw new RuntimeException("Server::addProcess() failed for [$id] [$class].");
            }
        }
    }

    /** @internal */
    public function closeRegistration(): void
    {
        $this->requireOpen();
        $this->registrationClosed = true;
    }

    public function registerCurrent(string $processId, string $processName, string $processGroup): ProcessReporter
    {
        if (isset($this->processes[$processId])) {
            throw new LogicException("Process [$processId] belongs to a custom process.");
        }
        Validation::id($processId);
        Validation::nameAndGroup($processId, $processName, $processGroup);
        return $this->register(new ProcessRegistration(
            $processId,
            $processName,
            $processGroup,
            getmypid(),
            ProcessSource::NATIVE
        ));
    }

    /** @internal */
    public function registerProcess(AbstractProcess $process): ProcessReporter
    {
        $config = $process->getConfig();
        return $this->register(new ProcessRegistration(
            $config->getProcessId(),
            $config->getProcessName(),
            $config->getProcessGroup(),
            getmypid(),
            ProcessSource::CUSTOM
        ));
    }

    public function getProcessInfo(string $processId): ?array
    {
        return $this->table->get($processId);
    }

    public function getProcessInfoList(): array
    {
        return $this->table->all();
    }

    private function requireOpen(): void
    {
        if ($this->registrationClosed) {
            throw new LogicException('Process registration is closed.');
        }
    }

    private function register(ProcessRegistration $registration): ProcessReporter
    {
        $id = $registration->processId;
        $pid = $registration->pid;
        if (($this->registered[$id] ?? null) === $pid) {
            throw new LogicException("Process [$id] already registered in PID $pid.");
        }
        $generation = $this->table->register($registration);
        $this->registered[$id] = $pid;
        return new ProcessReporter($this->table, $id, $generation);
    }
}
