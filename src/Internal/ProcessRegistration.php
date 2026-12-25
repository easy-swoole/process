<?php

declare(strict_types=1);

namespace EasySwoole\Process\Internal;

/** @internal */
final readonly class ProcessRegistration
{
    public function __construct(
        public string $processId,
        public string $processName,
        public string $processGroup,
        public int $pid,
        public ProcessSource $source
    ) {
    }
}
