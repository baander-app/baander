<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Interface\Console\AdminCommandSupport;
use App\SpokenAudio\Application\Port\PodcastCatalogReadInterface;
use App\SpokenAudio\Interface\Resource\PodcastEpisodeReviewResource;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of GET /api/admin/podcasts/review. */
#[AsCommand(
    name: 'app:podcast:review',
    description: 'List podcast episodes that cannot be played, and those whose date only the time of their file tells.',
)]
final class PodcastReviewCommand extends Command
{
    public function __construct(private readonly PodcastCatalogReadInterface $catalog)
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
            $reviews = AudiobookConsole::page($input) |> $this->catalog->reviews(...);
            $items = PodcastEpisodeReviewResource::collection($reviews->getItems()) |> array_values(...);
            $code = AdminCommandSupport::list(
                $input,
                $io,
                $items,
                ['Reason', 'Show', 'Date', 'File', 'Episode'],
                static fn (array $item): array => [
                    $item['reason'],
                    $item['episode']['show']['title'],
                    PodcastConsole::date($item['episode']),
                    $item['episode']['path'],
                    $item['episode']['publicId'],
                ],
                'No podcast episode needs a look.',
            );
            AudiobookConsole::total($input, $io, count($items), $reviews->getTotal());

            return $code;
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }
}
