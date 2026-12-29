<?php

declare(strict_types=1);

namespace App\Reading\Interface\Console;

use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Interface\Resource\IssueDetailResource;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use App\Shared\Interface\Request\PageNumberPagination;
use InvalidArgumentException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/** What the `app:reading:*` commands share: reading IDs and pages, and printing an issue. */
final class ReadingConsole
{
    private const int MAXIMUM_LIMIT = 100;

    /** @throws InvalidInputException */
    public static function publicId(mixed $value, string $label): PublicId
    {
        try {
            return PublicId::fromString(is_string($value) ? $value : '');
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException(sprintf('%s must be a public ID.', $label), previous: $error);
        }
    }

    public static function addPageOptions(Command $command): void
    {
        $command
            ->addOption('page', null, InputOption::VALUE_REQUIRED, 'The page of the list, counted from 1', '1')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Rows per page, between 1 and 100', '50');
    }

    /** @throws InvalidInputException */
    public static function page(InputInterface $input, string $query = ''): SearchOptions
    {
        try {
            $page = new PageNumberPagination(
                AdminCommandSupport::integerOption($input, 'page') ?? 1,
                AdminCommandSupport::integerOption($input, 'limit') ?? 50,
            );
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException('--page and --limit count from 1.', previous: $error);
        }
        if ($page->limit > self::MAXIMUM_LIMIT) {
            throw new InvalidInputException(sprintf('--limit must be between 1 and %d.', self::MAXIMUM_LIMIT));
        }

        return SearchOptions::create($query, $page->limit, $page->offset);
    }

    /** Tells how many rows a list has when it does not show all of them. */
    public static function total(InputInterface $input, SymfonyStyle $io, int $shown, int $total): void
    {
        if ($shown < $total && !AdminCommandSupport::wantsJson($input)) {
            $io->text(sprintf('%d of %d rows; read on with --page.', $shown, $total));
        }
    }

    /**
     * @param array<string, mixed> $issue an IssueSummaryResource or IssueDetailResource
     *
     * @return string such as "2026-12-19, week 51 of 2026, no. 398"
     */
    public static function designation(array $issue): string
    {
        ['date' => $date, 'week' => $week, 'number' => $number, 'year' => $year] = $issue['designation'];
        $ofYear = $date === null && $year !== null ? ' of ' . $year : '';
        $parts = array_filter([
            $date,
            $week === null ? null : 'week ' . $week . $ofYear,
            $number === null ? null : 'no. ' . $number . $ofYear,
        ]);

        return $parts === [] ? (string) ($year ?? '-') : implode(', ', $parts);
    }

    /**
     * Prints an issue with its files, or with `--json` the API's `data` object.
     *
     * @throws ReadingNotFoundException
     */
    public static function issue(InputInterface $input, SymfonyStyle $io, ReadingCatalogReadInterface $catalog, PublicId $id): int
    {
        $issue = $catalog->issue($id, LibraryReadScope::unrestricted(), member: null, administered: true)
            ?? throw ReadingNotFoundException::issue($id);
        $data = IssueDetailResource::from($issue);
        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $data);
        }

        $io->definitionList(
            ['Publication' => TerminalText::literal($data['publication']['title'] . ' (' . $data['publication']['publicId'] . ')')],
            ['Issue' => TerminalText::literal(self::designation($data))],
            ['Public ID' => TerminalText::literal($data['publicId'])],
            ['State' => TerminalText::literal($data['state'])],
            ['Pages' => TerminalText::literal((string) ($data['pageCount'] ?? '-'))],
        );
        $copies = array_map(static fn (array $copy): array => [
            $copy['path'],
            $copy['size'],
            $copy['pageCount'] ?? '-',
            AdminCommandSupport::yesNo($copy['hasText']),
            AdminCommandSupport::yesNo($copy['available']),
            $copy['publicId'],
        ], $data['copies']);
        $io->table(['Copy', 'Size', 'Pages', 'Text', 'File is there', 'Public ID'], TerminalText::literalRows($copies));

        return Command::SUCCESS;
    }
}
