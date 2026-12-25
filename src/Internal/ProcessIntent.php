<?php

declare(strict_types=1);

namespace EasySwoole\Process\Internal;

/** @internal */
enum ProcessIntent
{
    case RESTART;
    case STOP;
    case KILL;
}
