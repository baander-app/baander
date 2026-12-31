<?php

declare(strict_types=1);

namespace App\Reading\Interface\Console;

use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Interface\Resource\IssueSummaryResource;
use App\Reading\Interface\Resource\PublicationResource;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The console view of the reading routes under /api/reading, over every library. */
#[AsCommand(
    name: 'app:reading:list',
    description: 'List publications, the issues of one, or the files of one issue.',
)]
final class ReadingListCommand extends Command
{
    public function __construct(
        private readonly ReadingCatalogReadInterface $catalog,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('publication', null, InputOption::VALUE_REQUIRED, 'List the issues of the publication with this public ID, newest first')
            ->addOption('issue', null, InputOption::VALUE_REQUIRED, 'Show the issue with this public ID and its files')
            ->addOption('query', null, InputOption::VALUE_REQUIRED, 'Only publications whose title contains this text')
            ->addOption('library', null, InputOption::VALUE_REQUIRED, 'Only publications of the library with this public ID');
        ReadingConsole::addPageOptions($this);
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $issue = AdminCommandSupport::stringOption($input, 'issue');
            $publication = AdminCommandSupport::stringOption($input, 'publication');
            if ($issue !== null && $publication !== null) {
                throw new InvalidInputException('Give either --publication or --issue.');
            }

            return match (true) {
                $issue !== null => ReadingConsole::issue($input, $io, $this->catalog, AdminCommandSupport::publicId($issue, '--issue')),
                $publication !== null => $this->issues($input, $io, $publication),
                default => $this->publications($input, $io),
            };
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    private function publications(InputInterface $input, SymfonyStyle $io): int
    {
        $library = AdminCommandSupport::stringOption($input, 'library');
        $publications = $this->catalog->publications(
            ReadingConsole::page($input, AdminCommandSupport::stringOption($input, 'query') ?? ''),
            LibraryReadScope::unrestricted(),
            member: null,
            library: $library === null ? null : AdminCommandSupport::publicId($library, '--library'),
        );
        $items = PublicationResource::collection($publications->getItems()) |> array_values(...);
        $code = AdminCommandSupport::list(
            $input,
            $io,
            $items,
            ['Title', 'Issues', 'Latest issue', 'Public ID'],
            static fn (array $item): array => [
                $item['title'],
                $item['issueCount'],
                ReadingConsole::designation($item['latestIssue']),
                $item['publicId'],
            ],
            'No publications found.',
        );
        ReadingConsole::total($input, $io, count($items), $publications->getTotal());

        return $code;
    }

    private function issues(InputInterface $input, SymfonyStyle $io, string $publication): int
    {
        $id = AdminCommandSupport::publicId($publication, '--publication');
        $issues = $this->catalog->issues($id, ReadingConsole::page($input), LibraryReadScope::unrestricted(), member: null)
            ?? throw ReadingNotFoundException::publication($id);
        $items = IssueSummaryResource::collection($issues->getItems()) |> array_values(...);
        $code = AdminCommandSupport::list(
            $input,
            $io,
            $items,
            ['Issue', 'Kind', 'State', 'Pages', 'Public ID'],
            static fn (array $item): array => [
                ReadingConsole::designation($item),
                $item['kind'],
                $item['state'],
                $item['pageCount'] ?? '-',
                $item['publicId'],
            ],
            'No issues on this page.',
        );
        ReadingConsole::total($input, $io, count($items), $issues->getTotal());

        return $code;
    }
}
