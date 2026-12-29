<?php

declare(strict_types=1);

namespace Sparerow;

/** An expected stop. The message is written for the person, the code becomes the exit code. */
final class Fail extends \RuntimeException
{
    public const ERROR = 1;
    public const BLOCKED = 2;
    public const STOPPED = 3;

    public static function error(string $message): self
    {
        return new self($message, self::ERROR);
    }

    public static function blocked(string $message): self
    {
        return new self($message, self::BLOCKED);
    }

    public static function stopped(string $message): self
    {
        return new self($message, self::STOPPED);
    }
}
