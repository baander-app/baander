<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Interface\Console\AdminCommandSupport;
use App\SpokenAudio\Application\Port\AudiobookCatalogReadInterface;
use App\SpokenAudio\Interface\Resource\AudiobookReviewResource;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of GET /api/admin/audiobooks/review. */
#[AsCommand(
    name: 'app:audiobook:review',
    description: 'List audio files that cannot be played, and audiobooks whose author nothing names.',
)]
final class AudiobookReviewCommand extends Command
{
    public function __construct(private readonly AudiobookCatalogReadInterface $catalog)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        AudiobookConsole::addPageOptions($this);
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $reviews = $this->catalog->reviews(AudiobookConsole::page($input));
            $items = AudiobookReviewResource::collection($reviews->getItems()) |> array_values(...);
            $code = AdminCommandSupport::list(
                $input,
                $io,
                $items,
                ['Reason', 'Title', 'File', 'Audiobook'],
                static fn (array $item): array => [$item['reason'], $item['audiobook']['title'], $item['path'], $item['audiobook']['publicId']],
                'No audiobook needs a look.',
            );
            AudiobookConsole::total($input, $io, count($items), $reviews->getTotal());

            return $code;
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }
}
