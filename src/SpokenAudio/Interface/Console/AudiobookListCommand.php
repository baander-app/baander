<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Interface\Console\AdminCommandSupport;
use App\SpokenAudio\Application\Port\AudiobookCatalogReadInterface;
use App\SpokenAudio\Interface\Resource\AudiobookSummaryResource;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of GET /api/admin/audiobooks/{publicId}, and the list of all books. */
#[AsCommand(
    name: 'app:audiobook:list',
    description: 'List audiobooks, or show one with its files.',
)]
final class AudiobookListCommand extends Command
{
    public function __construct(private readonly AudiobookCatalogReadInterface $catalog)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('book', null, InputOption::VALUE_REQUIRED, 'Show the audiobook with this public ID and its files')
            ->addOption('query', null, InputOption::VALUE_REQUIRED, 'Only books with these words in the title, the series or the names of authors and narrators')
            ->addOption('library', null, InputOption::VALUE_REQUIRED, 'Only books of the library with this public ID');
        AudiobookConsole::addPageOptions($this);
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $book = AdminCommandSupport::stringOption($input, 'book');

            return $book === null
                ? $this->books($input, $io)
                : AudiobookConsole::book($input, $io, $this->catalog, AdminCommandSupport::publicId($book, '--book'));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    private function books(InputInterface $input, SymfonyStyle $io): int
    {
        $library = AdminCommandSupport::stringOption($input, 'library');
        $books = $this->catalog->books(
            AudiobookConsole::page($input, AdminCommandSupport::stringOption($input, 'query') ?? ''),
            $library === null ? null : AdminCommandSupport::publicId($library, '--library'),
        );
        $items = AudiobookSummaryResource::collection($books->getItems()) |> array_values(...);
        $code = AdminCommandSupport::list(
            $input,
            $io,
            $items,
            ['Title', 'Authors', 'Narrators', 'Series', 'Length', 'Public ID'],
            static fn (array $item): array => [
                $item['title'],
                implode(', ', $item['authors']) ?: '-',
                implode(', ', $item['narrators']) ?: '-',
                AudiobookConsole::series($item),
                AudiobookConsole::duration($item['durationMs']),
                $item['publicId'],
            ],
            'No audiobooks found.',
        );
        AudiobookConsole::total($input, $io, count($items), $books->getTotal());

        return $code;
    }
}
