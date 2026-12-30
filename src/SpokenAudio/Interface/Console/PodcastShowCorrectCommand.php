<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Interface\Console\AdminCommandSupport;
use App\SpokenAudio\Application\Command\CorrectShowCommand;
use App\SpokenAudio\Application\Command\ShowChange;
use App\SpokenAudio\Application\Port\PodcastCatalogReadInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of PATCH /api/admin/podcasts/shows/{publicId}. */
#[AsCommand(
    name: 'app:podcast:show:correct',
    description: 'Correct the title, author or description of a podcast show for good.',
)]
final class PodcastShowCorrectCommand extends Command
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
            ->addArgument('show', InputArgument::REQUIRED, 'The public ID of the show')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'The title')
            ->addOption('author', null, InputOption::VALUE_REQUIRED, 'The author; empty for none')
            ->addOption('description', null, InputOption::VALUE_REQUIRED, 'The description; empty for none');
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $id = AdminCommandSupport::publicId($input->getArgument('show'), 'The show');
            $this->support->dispatch(new CorrectShowCommand($id, self::change($input)));

            return PodcastConsole::show($input, $io, $this->catalog, $id);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    /** An option left out leaves its field alone, and an empty one empties it. */
    private static function change(InputInterface $input): ShowChange
    {
        return new ShowChange(array_filter([
            'title' => AdminCommandSupport::stringOption($input, 'title'),
            'author' => AdminCommandSupport::stringOption($input, 'author'),
            'description' => AdminCommandSupport::stringOption($input, 'description'),
        ], is_string(...)));
    }
}
