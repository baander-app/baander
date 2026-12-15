<?php

declare(strict_types=1);

namespace Baander\Configuration\Suites;

enum EntryKind: string
{
    case Suite = 'suite';
    case Preset = 'preset';
    case Hook = 'hook';
    case Child = 'child';

    /** The `scripts/test.php` subcommand that starts an entry of this kind. */
    public function subcommand(): string
    {
        return match ($this) {
            self::Suite, self::Preset => 'run',
            self::Hook => 'hook',
            self::Child => 'child',
        };
    }

    /** Suites and presets are listed and run; hooks and children are started by package code. */
    public function runnable(): bool
    {
        return $this === self::Suite || $this === self::Preset;
    }
}
