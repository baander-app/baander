<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

/** PostgreSQL's row lock modes, weakest first. Each conflicts with every mode its predecessor conflicts with. */
enum LockMode: int
{
    case KeyShare = 1;
    case Share = 2;
    case NoKeyUpdate = 3;
    case Update = 4;

    public function sql(): string
    {
        return match ($this) {
            self::KeyShare => 'FOR KEY SHARE',
            self::Share => 'FOR SHARE',
            self::NoKeyUpdate => 'FOR NO KEY UPDATE',
            self::Update => 'FOR UPDATE',
        };
    }

    public static function stronger(?self $a, self $b): self
    {
        return $a !== null && $a->value >= $b->value ? $a : $b;
    }
}
