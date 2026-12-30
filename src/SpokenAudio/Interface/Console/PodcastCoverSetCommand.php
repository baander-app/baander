<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Interface\Console\AdminCommandSupport;
use App\SpokenAudio\Application\Command\SetShowCoverCommand;
use App\SpokenAudio\Application\Port\PodcastCatalogReadInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of POST /api/admin/podcasts/shows/{publicId}/cover. */
#[AsCommand(
    name: 'app:podcast:cover:set',
    description: 'Choose the cover of a podcast show from an image file in the container.',
)]
final class PodcastCoverSetCommand extends Command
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
            ->addArgument('path', InputArgument::REQUIRED, 'A JPEG, PNG or WebP file of at most 10 MB; it is copied, not moved');
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $id = AdminCommandSupport::publicId($input->getArgument('show'), 'The show');
            $this->support->dispatch(new SetShowCoverCommand($id, (string) $input->getArgument('path')));

            return PodcastConsole::show($input, $io, $this->catalog, $id);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }
}
