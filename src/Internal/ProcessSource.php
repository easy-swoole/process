<?php

declare(strict_types=1);

namespace EasySwoole\Process\Internal;

/** @internal */
enum ProcessSource: int
{
    case CUSTOM = 1;
    case NATIVE = 2;
}
