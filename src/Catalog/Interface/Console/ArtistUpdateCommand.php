<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Console;

use App\Catalog\Application\Command\Artist\UpdateArtistCommand;
use App\Catalog\Interface\Resource\ArtistResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * The CLI counterpart of PATCH /api/artists/{publicId}.
 */
#[AsCommand(
    name: 'app:artist:update',
    description: "Change an artist's metadata, or lock and unlock its fields.",
)]
final class ArtistUpdateCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('public-id', InputArgument::REQUIRED, 'The public ID of the artist')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'The new name');
        ArtistMetadataOptions::add($this);
        FieldLockOptions::add($this);
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $artist = ArtistResource::from($this->support->dispatch(new UpdateArtistCommand(
                publicId: (string) $input->getArgument('public-id'),
                name: AdminCommandSupport::stringOption($input, 'name'),
                country: AdminCommandSupport::stringOption($input, 'country'),
                gender: AdminCommandSupport::stringOption($input, 'gender'),
                type: AdminCommandSupport::stringOption($input, 'type'),
                disambiguation: AdminCommandSupport::stringOption($input, 'disambiguation'),
                sortName: AdminCommandSupport::stringOption($input, 'sort-name'),
                biography: AdminCommandSupport::stringOption($input, 'biography'),
                lock: FieldLockOptions::read($input, FieldLockOptions::LOCK),
                unlock: FieldLockOptions::read($input, FieldLockOptions::UNLOCK),
            )));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $artist);
        }

        sprintf('Artist "%s" (%s) updated.', $artist['name'], $artist['publicId']) |> TerminalText::clean(...) |> $io->success(...);

        return Command::SUCCESS;
    }
}
