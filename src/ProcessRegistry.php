<?php

declare(strict_types=1);

namespace EasySwoole\Process;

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
        Validation::identity($id, $config->getProcessName(), $config->getProcessGroup());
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
                throw new RuntimeException("Server::addProcess() failed for [$id] [" . $process::class . '].');
            }
        }
    }

    /** @internal Check definition identities before closing registration for either owner. */
    public function closeRegistration(): void
    {
        $this->requireOpen();
        foreach ($this->processes as $id => $process) {
            $config = $process->getConfig();
            if ($config->getProcessId() !== (string) $id) {
                throw new LogicException("Definition key changed for [$id].");
            }
            Validation::identity((string) $id, $config->getProcessName(), $config->getProcessGroup());
        }
        $this->registrationClosed = true;
    }

    public function registerCurrent(string $processId, string $processName, string $processGroup): ProcessReporter
    {
        if (isset($this->processes[$processId])) {
            throw new LogicException("Process [$processId] belongs to a custom process.");
        }
        return $this->register($processId, $processName, $processGroup, false);
    }

    /** @internal */
    public function registerProcess(AbstractProcess $process): ProcessReporter
    {
        $config = $process->getConfig();
        $id = $config->getProcessId();
        if ($this->getProcess($id) !== $process) {
            throw new LogicException("Process [$id] does not belong to this registry.");
        }
        return $this->register($id, $config->getProcessName(), $config->getProcessGroup(), true);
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

    private function register(string $id, string $name, string $group, bool $custom): ProcessReporter
    {
        $pid = getmypid();
        if (($this->registered[$id] ?? null) === $pid) {
            throw new LogicException("Process [$id] already registered in PID $pid.");
        }
        $generation = $this->table->register($id, $pid, [
            'processName' => $name,
            'processGroup' => $group,
            'custom' => $custom,
        ]);
        $this->registered[$id] = $pid;
        return new ProcessReporter($this->table, $id, $generation, $pid);
    }
}
