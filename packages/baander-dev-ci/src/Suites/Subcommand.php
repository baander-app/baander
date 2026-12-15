<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Configuration\Suites\EntryKind;

enum Subcommand: string
{
    case List = 'list';
    case Run = 'run';
    case Hook = 'hook';
    case Child = 'child';
    case Select = 'select';
    case Help = 'help';

    /** Whether this subcommand starts entries of the kind; `run` refuses hooks and children. */
    public function admits(EntryKind $kind): bool
    {
        return match ($this) {
            self::Run => $kind->runnable(),
            self::Hook => $kind === EntryKind::Hook,
            self::Child => $kind === EntryKind::Child,
            self::List, self::Select, self::Help => false,
        };
    }
}
