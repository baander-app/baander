<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Interface\Console\AdminCommandSupport;
use App\SpokenAudio\Application\Command\CorrectEpisodeCommand;
use App\SpokenAudio\Application\Command\EpisodeChange;
use App\SpokenAudio\Application\Port\PodcastCatalogReadInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of PATCH /api/admin/podcasts/episodes/{publicId}. */
#[AsCommand(
    name: 'app:podcast:episode:correct',
    description: 'Correct the title, date, season, number or description of a podcast episode for good.',
)]
final class PodcastEpisodeCorrectCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
        private readonly PodcastCatalogReadInterface $catalog,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('episode', InputArgument::REQUIRED, 'The public ID of the episode')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'The title')
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'The day on which it came out, such as 2026-03-01')
            ->addOption('season', null, InputOption::VALUE_REQUIRED, 'The season; empty for none')
            ->addOption('number', null, InputOption::VALUE_REQUIRED, 'The number; empty for none')
            ->addOption('description', null, InputOption::VALUE_REQUIRED, 'The description; empty for none');
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $id = AdminCommandSupport::publicId($input->getArgument('episode'), 'The episode');
            $this->support->dispatch(new CorrectEpisodeCommand($id, self::change($input)));

            return PodcastConsole::episode($input, $io, $this->catalog, $id);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    /** An option left out leaves its field alone, and an empty one empties it. */
    private static function change(InputInterface $input): EpisodeChange
    {
        $fields = array_filter([
            'title' => AdminCommandSupport::stringOption($input, 'title'),
            'date' => AdminCommandSupport::stringOption($input, 'date'),
            'description' => AdminCommandSupport::stringOption($input, 'description'),
        ], is_string(...));
        foreach (['season', 'number'] as $field) {
            $value = AdminCommandSupport::stringOption($input, $field);
            if ($value !== null) {
                $fields[$field] = $value === '' ? null : AdminCommandSupport::integerOption($input, $field);
            }
        }

        return new EpisodeChange($fields);
    }
}
