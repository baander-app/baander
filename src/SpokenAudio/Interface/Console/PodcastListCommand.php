<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Port\PodcastCatalogReadInterface;
use App\SpokenAudio\Interface\Resource\AdministeredPodcastEpisodeResource;
use App\SpokenAudio\Interface\Resource\PodcastShowResource;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of the GET routes below /api/admin/podcasts, and the list of all shows. */
#[AsCommand(
    name: 'app:podcast:list',
    description: 'List podcast shows, the episodes of one show, or show one episode.',
)]
final class PodcastListCommand extends Command
{
    public function __construct(private readonly PodcastCatalogReadInterface $catalog)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('show', null, InputOption::VALUE_REQUIRED, 'List the episodes of the show with this public ID')
            ->addOption('episode', null, InputOption::VALUE_REQUIRED, 'Show the episode with this public ID')
            ->addOption('query', null, InputOption::VALUE_REQUIRED, 'Only shows with these words in the title or the author, or with --show episodes with them in the title')
            ->addOption('library', null, InputOption::VALUE_REQUIRED, 'Only shows of the library with this public ID');
        AudiobookConsole::addPageOptions($this);
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $show = AdminCommandSupport::stringOption($input, 'show');
            $episode = AdminCommandSupport::stringOption($input, 'episode');

            return match (true) {
                $episode !== null => PodcastConsole::episode($input, $io, $this->catalog, AdminCommandSupport::publicId($episode, '--episode')),
                $show !== null => $this->episodes($input, $io, AdminCommandSupport::publicId($show, '--show')),
                default => $this->shows($input, $io),
            };
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    private function shows(InputInterface $input, SymfonyStyle $io): int
    {
        $library = AdminCommandSupport::stringOption($input, 'library');
        $shows = $this->catalog->shows(
            AudiobookConsole::page($input, AdminCommandSupport::stringOption($input, 'query') ?? ''),
            $library === null ? null : AdminCommandSupport::publicId($library, '--library'),
        );
        $items = PodcastShowResource::collection($shows->getItems()) |> array_values(...);
        $code = AdminCommandSupport::list(
            $input,
            $io,
            $items,
            ['Title', 'Author', 'Episodes', 'Newest', 'Public ID'],
            static fn (array $item): array => [$item['title'], $item['author'] ?? '-', $item['episodeCount'], $item['latestOn'] ?? '-', $item['publicId']],
            'No podcasts found.',
        );
        AudiobookConsole::total($input, $io, count($items), $shows->getTotal());

        return $code;
    }

    private function episodes(InputInterface $input, SymfonyStyle $io, PublicId $show): int
    {
        if ($this->catalog->show($show) === null) {
            throw PodcastNotFoundException::show($show);
        }
        $episodes = $this->catalog->episodesOf($show, AudiobookConsole::page($input, AdminCommandSupport::stringOption($input, 'query') ?? ''));
        $items = AdministeredPodcastEpisodeResource::collection($episodes->getItems()) |> array_values(...);
        $code = AdminCommandSupport::list(
            $input,
            $io,
            $items,
            ['Date', 'Title', 'Length', 'Condition', 'File is there', 'File', 'Public ID'],
            static fn (array $item): array => [
                PodcastConsole::date($item),
                $item['title'],
                AudiobookConsole::duration($item['durationMs']),
                $item['condition'],
                AdminCommandSupport::yesNo($item['available']),
                $item['path'],
                $item['publicId'],
            ],
            'No episodes found.',
        );
        AudiobookConsole::total($input, $io, count($items), $episodes->getTotal());

        return $code;
    }
}
