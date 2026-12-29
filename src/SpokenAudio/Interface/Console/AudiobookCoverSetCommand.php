<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Interface\Console\AdminCommandSupport;
use App\SpokenAudio\Application\Command\SetBookCoverCommand;
use App\SpokenAudio\Application\Port\AudiobookCatalogReadInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of POST /api/admin/audiobooks/{publicId}/cover. */
#[AsCommand(
    name: 'app:audiobook:cover:set',
    description: 'Choose the cover of an audiobook from an image file in the container.',
)]
final class AudiobookCoverSetCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
        private readonly AudiobookCatalogReadInterface $catalog,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('book', InputArgument::REQUIRED, 'The public ID of the audiobook')
            ->addArgument('path', InputArgument::REQUIRED, 'A JPEG, PNG or WebP file of at most 10 MB; it is copied, not moved');
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $id = AdminCommandSupport::publicId($input->getArgument('book'), 'The audiobook');
            $this->support->dispatch(new SetBookCoverCommand($id, (string) $input->getArgument('path')));

            return AudiobookConsole::book($input, $io, $this->catalog, $id);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }
}
