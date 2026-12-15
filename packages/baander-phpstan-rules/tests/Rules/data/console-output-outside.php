<?php

declare(strict_types=1);

namespace App\Tests\ConsoleOutputFixture;

use Symfony\Component\Console\Style\SymfonyStyle;

/** Test code prints what it likes. */
final class TestCommandOutput
{
    public function print(SymfonyStyle $io, string $name): void
    {
        $io->text($name);
        $io->definitionList(['Name' => $name]);
    }
}

namespace App\ConsoleOutputFixture\Shared;

use Swoole\Table;

/** A Swoole table is a shared-memory store, not console output, whatever its methods are called. */
final class SharedState
{
    public function store(Table $table, string $name): void
    {
        $table->set($name, ['name' => $name]);
        $table->setRows([[$name]]);
    }
}

namespace Baander\ConsoleOutputFixture;

use Symfony\Component\Console\Style\SymfonyStyle;

/** Code outside the application, such as the workflow tooling, is not checked. */
final class ToolingOutput
{
    public function print(SymfonyStyle $io, string $name): void
    {
        $io->text($name);
    }
}
