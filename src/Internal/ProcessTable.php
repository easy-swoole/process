<?php

declare(strict_types=1);

namespace EasySwoole\Process\Internal;

use LogicException;
use RuntimeException;
use Swoole\Table;

/** @internal One permanent row per logical process, shared across forks. */
final class ProcessTable
{
    private const SAMPLE = [
        'lastHeartbeatAt', 'lastHeartbeatDelayMs', 'maxHeartbeatDelayMs',
        'maxHeartbeatDelayAt', 'memoryUsage', 'memoryPeakUsage',
    ];

    private readonly Table $table;

    public function __construct(int $capacity)
    {
        $this->table = new Table($capacity);
        $columns = [
            'processName' => [Table::TYPE_STRING, Validation::NAME_BYTES],
            'processGroup' => [Table::TYPE_STRING, Validation::GROUP_BYTES],
        ] + array_fill_keys([
            'source', 'generation', 'pid', 'parentPid', 'registeredAt',
            'heartbeatGeneration', 'shutdownGeneration', 'shutdownAt', ...self::SAMPLE,
        ], [Table::TYPE_INT, 8]);
        foreach ($columns as $key => [$type, $size]) {
            if (!$this->table->column($key, $type, $size)) {
                throw new RuntimeException("Failed to define process column [$key].");
            }
        }
        if (!$this->table->create()) {
            throw new RuntimeException('Failed to create shared process table.');
        }
    }

    /** @param array{processName:string,processGroup:string,custom:bool} $registration */
    public function register(string $processId, int $pid, array $registration): int
    {
        $name = $registration['processName'];
        $group = $registration['processGroup'];
        Validation::id($processId);
        Validation::nameAndGroup($processId, $name, $group);
        $source = $registration['custom'] ? 1 : 2;
        $old = $this->read($processId);
        if ($old !== null && $old['source'] !== $source) {
            throw new LogicException("Registration source changed for [$processId].");
        }

        // New registrations for the same key are serialized by the process owner.
        $generation = ($old['generation'] ?? 0) + 1;
        $parent = function_exists('posix_getppid') ? posix_getppid() : -1;
        $this->write($processId, [
            'source' => $source,
            'processName' => $name,
            'processGroup' => $group,
            'generation' => $generation,
            'pid' => $pid,
            'parentPid' => $parent > 0 ? $parent : -1,
            'registeredAt' => (int) (microtime(true) * 1000),
            'shutdownGeneration' => 0,
            'shutdownAt' => -1,
            'heartbeatGeneration' => 0,
        ] + array_fill_keys(self::SAMPLE, -1));
        return $generation;
    }

    public function heartBeat(string $processId, int $generation, array $sample): bool
    {
        if (!$this->matches($processId, $generation)) {
            return false;
        }

        // A successor may register after matches(). Never write identity or shutdown fields here.
        $patch = ['heartbeatGeneration' => $generation];
        foreach (self::SAMPLE as $field) {
            $patch[$field] = $sample[$field] ?? -1;
        }
        $this->write($processId, $patch);
        return true;
    }

    public function shutdown(string $processId, int $generation, int $atMs): void
    {
        if ($this->matches($processId, $generation)) {
            $this->write($processId, ['shutdownGeneration' => $generation, 'shutdownAt' => $atMs]);
        }
    }

    public function exists(string $processId): bool
    {
        return $this->table->exists($processId);
    }

    public function get(string $processId): ?array
    {
        // 超长 Key 可能命中同一哈希桶内的 63 字节前缀，不能把该行当作查询结果。
        if (strlen($processId) > Validation::ID_BYTES) {
            return null;
        }
        $row = $this->read($processId);
        return $row === null ? null : $this->export($processId, $row);
    }

    public function all(): array
    {
        $result = [];
        foreach ($this->table as $id => $row) {
            $this->checkIdentity($id, $row);
            $result[$id] = $this->export($id, $row);
        }
        return $result;
    }

    private function read(string $id): ?array
    {
        $row = $this->table->get($id);
        if ($row === false) {
            return null;
        }
        $this->checkIdentity($id, $row);
        return $row;
    }

    private function checkIdentity(string $id, array $row): void
    {
        if ($row['generation'] < 1 || $row['pid'] < 1 || $row['registeredAt'] < 1
            || !in_array($row['source'], [1, 2], true)
            || trim($row['processName']) === '' || trim($row['processGroup']) === '') {
            throw new RuntimeException("Incomplete process identity for [$id].");
        }
    }

    private function matches(string $id, int $generation): bool
    {
        $row = $this->table->get($id);
        if ($row === false) {
            throw new RuntimeException("Missing registration for [$id].");
        }
        // fork 会继承 Reporter，只有当前代的实际登记进程可以写入。
        if ($row['generation'] === $generation && $row['pid'] === getmypid()) {
            return true;
        }
        // 失配时区分正常换代与残缺记录，正常心跳不重复校验名称和分组。
        $this->checkIdentity($id, $row);
        return false;
    }

    private function write(string $id, array $fields): void
    {
        if (!$this->table->set($id, $fields)) {
            throw new RuntimeException("Failed to write shared process row [$id].");
        }
    }

    private function export(string $id, array $row): array
    {
        $info = [
            'processId' => $id,
            'processName' => $row['processName'],
            'processGroup' => $row['processGroup'],
            'generation' => $row['generation'],
            'pid' => $row['pid'],
            'parentPid' => $row['parentPid'] === -1 ? null : $row['parentPid'],
            'registeredAt' => $row['registeredAt'],
            'shutdownAt' => $row['shutdownGeneration'] === $row['generation'] && $row['shutdownAt'] !== -1
                ? $row['shutdownAt'] : null,
        ];
        $current = $row['heartbeatGeneration'] === $row['generation'];
        foreach (self::SAMPLE as $field) {
            $info[$field] = $current && $row[$field] !== -1 ? $row[$field] : null;
        }
        return $info;
    }
}
