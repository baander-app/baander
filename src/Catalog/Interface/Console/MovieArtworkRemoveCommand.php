<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Console;

use App\Catalog\Application\Command\MovieArtwork\MovieArtworkKind;
use App\Catalog\Application\Command\MovieArtwork\RemoveMovieArtworkCommand;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * The CLI counterpart of DELETE /api/movies/{publicId}/artwork/{kind}.
 */
#[AsCommand(
    name: 'app:movie:artwork:remove',
    description: "Remove a movie's poster or backdrop and delete its uploaded image files.",
)]
final class MovieArtworkRemoveCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('public-id', InputArgument::REQUIRED, 'The movie public ID')
            ->addArgument('kind', InputArgument::REQUIRED, 'The artwork slot: poster or backdrop');
        AdminCommandSupport::addForceOption($this);
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $publicId = (string) $input->getArgument('public-id');

        try {
            $kind = MovieArtworkKind::fromInput((string) $input->getArgument('kind'));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        $kindName = $kind->label();
        $kindLabel = strtolower($kindName);
        $refused = AdminCommandSupport::confirm(
            $input,
            $io,
            sprintf('Remove the %s of movie %s and delete its uploaded image files?', $kindLabel, $publicId),
        );
        if ($refused !== null) {
            return $refused;
        }

        try {
            $this->support->dispatch(new RemoveMovieArtworkCommand($publicId, $kind));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        if (!AdminCommandSupport::wantsJson($input)) {
            $io->success(sprintf('Movie %s of %s removed.', $kindLabel, $publicId));
        }

        return Command::SUCCESS;
    }
}
