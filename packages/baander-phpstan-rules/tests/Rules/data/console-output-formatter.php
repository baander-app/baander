<?php

declare(strict_types=1);

namespace App\ConsoleOutputFixture;

use Baander\PHPStan\Tests\Rules\Data\ConsoleOutput\AdminCommandSupport;
use Baander\PHPStan\Tests\Rules\Data\ConsoleOutput\Kind;
use Baander\PHPStan\Tests\Rules\Data\ConsoleOutput\PublicId;
use Baander\PHPStan\Tests\Rules\Data\ConsoleOutput\SongDeletePreview;
use Baander\PHPStan\Tests\Rules\Data\ConsoleOutput\TerminalText;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableCell;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Each line marked with "// unescaped <sink>" is reported; every other sink call is accepted. */
final class FormatterSinks
{
    public function stored(): string
    {
        return 'stored';
    }

    public function text(SymfonyStyle $io): void
    {
        $name = $this->stored();
        $io->text($name); // unescaped text()
        $io->text(TerminalText::literal($name));
        $io->text($name |> TerminalText::literal(...));
        $name |> $io->text(...); // unescaped text()
        $name |> TerminalText::literal(...) |> $io->text(...);
        $io->text([$name, 'constant']); // unescaped text()
        $io->text(['<info>constant</info>', TerminalText::literal($name)]);
        $io->comment($name); // unescaped comment()
        $io->title($name); // unescaped title()
        $io->section(TerminalText::literal($name));
        $io->writeln($name); // unescaped writeln()
        $io->write($name, true); // unescaped write()
    }

    public function progressAndSections(ProgressBar $bar, ConsoleSectionOutput $section): void
    {
        $bar->setMessage($this->stored()); // unescaped setMessage()
        $bar->setMessage(TerminalText::literal($this->stored()));
        $section->overwrite($this->stored()); // unescaped overwrite()
        $section->overwrite(TerminalText::literal($this->stored()));
    }

    public function nullsafe(?SymfonyStyle $io): void
    {
        $io?->text($this->stored()); // unescaped text()
        $io?->text(TerminalText::literal($this->stored()));
        $io?->askFile($this->stored()); // unescaped askFile()
    }

    public function safeValues(SymfonyStyle $io, int $count, float $ratio, Kind $kind, \DateTimeImmutable $at, PublicId $id, bool $flag): void
    {
        $io->text('<info>Done</info>');
        $io->writeln((string) $count);
        $io->text($kind->value);
        $io->text($kind->noun());
        $io->text(sprintf('%d of %s at %s (%s), %.1f', $count, $kind->value, $at->format('c'), $id->toString(), $ratio));
        $io->text(sprintf('%d of %s', $count, $this->stored())); // unescaped text()
        $io->text(AdminCommandSupport::yesNo($flag) . ' ' . Helper::formatMemory($count) . ' ' . Helper::formatTime($ratio));
        $io->text("{$count} songs, {$kind->value}");
        $io->text("{$this->stored()} songs"); // unescaped text()
        $io->text($flag ? 'on' : TerminalText::literal($this->stored()));
        $io->text($flag ? 'on' : $this->stored()); // unescaped text()
        $io->text(match ($kind) {
            Kind::Album => 'album',
            Kind::Song => TerminalText::literal($this->stored()),
        });
        $io->text(TerminalText::literal($this->stored()) ?? 'none');
        $io->text(implode(', ', [$count, 'constant', TerminalText::literal($this->stored())]));
        $io->text(implode(', ', [$this->stored()])); // unescaped text()
        $io->text(implode(', ', array_map(static fn (string $name): string => TerminalText::literal($name), [$this->stored()])));
        $io->text(implode(', ', array_map(TerminalText::literal(...), [$this->stored()])));
        $io->text(implode(', ', array_map(static fn (string $name): string => $name, [$this->stored()]))); // unescaped text()
        $io->text(implode(', ', array_map(static fn (int $value): int => $value * 2, [$count])));
    }

    public function definitionList(SymfonyStyle $io, int $count): void
    {
        $name = $this->stored();
        $io->definitionList(
            $name,
            ['Name' => $name], // unescaped definitionList()
            ['Escaped' => TerminalText::literal($name)],
            ['Piped' => $name |> TerminalText::literal(...)],
            new TableSeparator(),
            ['Count' => (string) $count],
            ['Choice' => $count > 1 ? $name |> TerminalText::literal(...) : 'none'],
        );
    }

    public function tables(SymfonyStyle $io, OutputInterface $output, int $count): void
    {
        $name = $this->stored();
        $io->table(['Name', $name], [[$name, $count]]); // unescaped table()
        $io->table(['Name', $name], TerminalText::literalRows([[$name, $count]]));
        $io->table(['Count'], [[$count, new TableSeparator(), new TableCell('constant')]]);
        $io->table(['Cell'], [[new TableCell($name)]]); // unescaped table()
        $io->horizontalTable(['Name'], [[$name]]); // unescaped horizontalTable()
        $io->horizontalTable(['Name'], [array_map(TerminalText::literal(...), [$name])]);
        $table = new Table($output);
        $table->setHeaders([$name]);
        $table->setRows([[$name]]); // unescaped setRows()
        $table->setRows(TerminalText::literalRows([[$name]]));
        $table->addRow([$name]); // unescaped addRow()
        $table->setHeaderTitle($name); // unescaped setHeaderTitle()
    }

    /** @param list<string> $names */
    public function prompts(SymfonyStyle $io, array $names): void
    {
        $name = $this->stored();
        $io->confirm($name); // unescaped confirm()
        $io->confirm(TerminalText::literal($name));
        $io->ask($name); // unescaped ask()
        $io->choice('Pick one', $names); // unescaped choice()
        $io->choice('Pick one', array_map(TerminalText::literal(...), $names));
        $io->tree([$name]); // unescaped tree()
        $io->tree([TerminalText::literal($name)]);
        $io->listing($names); // unescaped listing()
        $io->listing(array_map(TerminalText::literal(...), $names));
    }

    /** The song delete preview before its values were escaped. */
    public function songDeletePreview(SymfonyStyle $io, SongDeletePreview $preview): void
    {
        $io->definitionList(
            ['Song' => sprintf('%s (%s)', $preview->title, $preview->publicId)], // unescaped definitionList()
            ['Album' => $preview->album !== null ? sprintf('%s (%s)', $preview->album['title'], $preview->album['id']) : 'none'], // unescaped definitionList()
            ['File' => sprintf('%s (%s)', $preview->path, Helper::formatMemory($preview->size))], // unescaped definitionList()
            ['Playlists losing it' => $preview->playlistNames !== [] ? implode(', ', $preview->playlistNames) : 'none'], // unescaped definitionList()
        );
    }
}
