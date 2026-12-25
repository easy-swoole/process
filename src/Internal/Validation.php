<?php

declare(strict_types=1);

namespace EasySwoole\Process\Internal;

use InvalidArgumentException;

/** @internal */
final class Validation
{
    public const ID_BYTES = 63;
    public const NAME_BYTES = 256;
    public const GROUP_BYTES = 128;

    public static function id(string $id): void
    {
        if (strlen($id) > self::ID_BYTES || str_contains($id, "\0") || self::blank($id)) {
            throw new InvalidArgumentException('processId must be non-blank, NUL-free and at most 63 bytes.');
        }
    }

    public static function nameAndGroup(string $id, string $name, string $group): void
    {
        if (strlen($name) > self::NAME_BYTES || self::blank($name)) {
            throw new InvalidArgumentException("Invalid processName for [$id].");
        }
        if (strlen($group) > self::GROUP_BYTES || self::blank($group)) {
            throw new InvalidArgumentException("Invalid processGroup for [$id].");
        }
    }

    private static function blank(string $value): bool
    {
        return trim($value) === '' || preg_match('/^\s+$/u', $value) === 1;
    }
}
