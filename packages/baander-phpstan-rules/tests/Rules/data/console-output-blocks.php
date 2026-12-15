<?php

declare(strict_types=1);

namespace App\ConsoleOutputFixture;

use Baander\PHPStan\Tests\Rules\Data\ConsoleOutput\AdminCommandSupport;
use Baander\PHPStan\Tests\Rules\Data\ConsoleOutput\TerminalText;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Block messages, raw and plain output, and escaping twice; marked lines are reported. */
final class OtherSinks
{
    public function stored(): string
    {
        return 'stored';
    }

    public function blocks(SymfonyStyle $io): void
    {
        $name = $this->stored();
        $io->success(TerminalText::literal($name)); // escapedBlock success()
        $io->success(TerminalText::clean($name));
        $io->success($name);
        $io->error(sprintf('Failed: %s', TerminalText::literal($name))); // escapedBlock error()
        sprintf('Saved %s', $name) |> TerminalText::literal(...) |> $io->warning(...); // escapedBlock warning()
        sprintf('Saved %s', $name) |> TerminalText::clean(...) |> $io->note(...);
        $io->outlineSuccess(TerminalText::literal($name)); // escapedBlock outlineSuccess()
        $io->block($name, escape: false); // unescaped block()
        $io->block(TerminalText::literal($name), escape: false);
        $io->block($name, 'INFO');
        $io->block(TerminalText::literal($name)); // escapedBlock block()
    }

    /** @param array<string, mixed> $data */
    public function raw(OutputInterface $output, SymfonyStyle $io, array $data, int $width): void
    {
        $name = $this->stored();
        $lines = [$name];
        $output->writeln(TerminalText::clean($name), OutputInterface::OUTPUT_RAW);
        $io->writeln(AdminCommandSupport::prettyJson($data), OutputInterface::OUTPUT_RAW);
        $output->writeln(json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        $output->writeln(json_encode($data), OutputInterface::OUTPUT_RAW);
        $output->writeln(TerminalText::literal($name), OutputInterface::OUTPUT_RAW); // raw writeln()
        $output->writeln($name, OutputInterface::OUTPUT_RAW); // raw writeln()
        $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW); // raw writeln()
        $output->writeln($name, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_VERBOSE); // raw writeln()
        $output->writeln($name, options: OutputInterface::OUTPUT_RAW); // raw writeln()
        $output->write($name, false, OutputInterface::OUTPUT_RAW); // raw write()
        $output->write(TerminalText::clean($name), false, OutputInterface::OUTPUT_RAW);
        // The log viewer's three raw writes.
        $output->write("\033[?1049h\033[?25l", false, OutputInterface::OUTPUT_RAW);
        $output->write("\033[H\033[2J".implode("\r\n", array_map(static fn (string $line): string => TerminalText::clip($line, $width), $lines)), false, OutputInterface::OUTPUT_RAW);
        $output->write("\033[?25h\033[?1049l", false, OutputInterface::OUTPUT_RAW);
        $output->writeln($name, OutputInterface::OUTPUT_PLAIN); // plain writeln()
        $output->writeln('constant', OutputInterface::OUTPUT_PLAIN);
        $output->writeln(TerminalText::literal($name), OutputInterface::OUTPUT_NORMAL);
    }

    public function twice(): void
    {
        $name = $this->stored();
        TerminalText::literal(TerminalText::literal($name)); // doubleEscape literal
        $name |> TerminalText::literal(...) |> TerminalText::literal(...); // doubleEscape literal
        TerminalText::literalRows(TerminalText::literalRows([[$name]])); // doubleEscape literalRows
        TerminalText::literal(TerminalText::clean($name));
    }
}
