<?php

declare(strict_types=1);

namespace EasySwoole\Process;

enum PipeType: int
{
    case NONE = 0;
    case STREAM = 1;
    case DGRAM = 2;
}
