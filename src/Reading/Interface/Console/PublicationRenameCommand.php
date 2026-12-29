<?php

declare(strict_types=1);

namespace App\Reading\Interface\Console;

use App\Reading\Application\Command\RenamePublicationCommand;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Interface\Resource\PublicationResource;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of PATCH /api/admin/reading/publications/{publicId}. */
#[AsCommand(
    name: 'app:reading:publication:rename',
    description: 'Rename a publication for good.',
)]
final class PublicationRenameCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
        private readonly ReadingCatalogReadInterface $catalog,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('publication', InputArgument::REQUIRED, 'The public ID of the publication')
            ->addArgument('title', InputArgument::REQUIRED, 'The new title');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $id = AdminCommandSupport::publicId($input->getArgument('publication'), 'The publication');
            $this->support->dispatch(new RenamePublicationCommand($id, (string) $input->getArgument('title')));
            $publication = $this->catalog->publication($id, LibraryReadScope::unrestricted(), member: null, administered: true)
                ?? throw ReadingNotFoundException::publication($id);
            if (AdminCommandSupport::wantsJson($input)) {
                return AdminCommandSupport::json($io, PublicationResource::from($publication));
            }
            sprintf('The publication is now called "%s".', $publication->title) |> TerminalText::clean(...) |> $io->success(...);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }
}
