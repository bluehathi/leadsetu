<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A publish failure that says whether trying again can help.
 *
 * temporary: safe to retry automatically.
 * permanent: someone has to fix something first.
 * uncertain: the post may already be live, so only a person can decide.
 */
class PublishException extends RuntimeException
{
    public const TEMPORARY = 'temporary';
    public const PERMANENT = 'permanent';
    public const UNCERTAIN = 'uncertain';

    public function __construct(string $message, public readonly string $kind = self::PERMANENT)
    {
        parent::__construct($message);
    }

    public static function temporary(string $message): self
    {
        return new self($message, self::TEMPORARY);
    }

    public static function permanent(string $message): self
    {
        return new self($message, self::PERMANENT);
    }

    public static function uncertain(string $message): self
    {
        return new self($message, self::UNCERTAIN);
    }
}
