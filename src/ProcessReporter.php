<?php

declare(strict_types=1);

namespace EasySwoole\Process;

use EasySwoole\Process\Internal\ProcessTable;

final class ProcessReporter
{
    public const HEARTBEAT_INTERVAL_MS = 100;

    private bool $closed = false;
    private ?int $lastTick = null;
    private ?int $maxDelay = null;
    private ?int $maxDelayAt = null;

    /** @internal */
    public function __construct(
        private readonly ProcessTable $table,
        private readonly string $processId,
        private readonly int $generation,
        private readonly int $pid
    ) {
    }

    public function getGeneration(): int
    {
        return $this->generation;
    }

    public function heartBeat(): bool
    {
        if ($this->closed || getmypid() !== $this->pid) {
            return false;
        }
        $now = hrtime(true);
        $timestamp = (int) (microtime(true) * 1000);
        $delay = null;
        if ($this->lastTick !== null) {
            $delay = max(0, intdiv($now - $this->lastTick, 1_000_000) - self::HEARTBEAT_INTERVAL_MS);
            if ($this->maxDelay === null || $delay > $this->maxDelay) {
                $this->maxDelay = $delay;
                $this->maxDelayAt = $timestamp;
            }
        }
        $this->lastTick = $now;

        return $this->table->heartBeat($this->processId, $this->generation, $this->pid, [
            'lastHeartbeatAt' => $timestamp,
            'lastHeartbeatDelayMs' => $delay,
            'maxHeartbeatDelayMs' => $this->maxDelay,
            'maxHeartbeatDelayAt' => $this->maxDelayAt,
            'memoryUsage' => memory_get_usage(),
            'memoryPeakUsage' => memory_get_peak_usage(true),
        ]);
    }

    public function shutdown(): void
    {
        if ($this->closed || getmypid() !== $this->pid) {
            return;
        }
        $this->closed = true;
        $this->table->shutdown($this->processId, $this->generation, $this->pid, (int) (microtime(true) * 1000));
    }
}
