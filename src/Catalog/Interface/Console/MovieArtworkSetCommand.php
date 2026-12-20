<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Console;

use App\Catalog\Application\Command\MovieArtwork\MovieArtworkKind;
use App\Catalog\Application\Command\MovieArtwork\SetMovieArtworkCommand;
use App\Catalog\Interface\Resource\CoverImageResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * The CLI counterpart of POST /api/movies/{publicId}/artwork/{kind}.
 */
#[AsCommand(
    name: 'app:movie:artwork:set',
    description: "Set or replace a movie's poster or backdrop from an image file in the container.",
)]
final class MovieArtworkSetCommand extends Command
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
            ->addArgument('kind', InputArgument::REQUIRED, 'The artwork slot: poster or backdrop')
            ->addArgument('path', InputArgument::REQUIRED, 'A JPEG, PNG or WebP file of at most 10 MB; it is copied, not moved');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $kind = MovieArtworkKind::fromInput((string) $input->getArgument('kind'));
            $artwork = CoverImageResource::from($this->support->dispatch(new SetMovieArtworkCommand(
                publicId: (string) $input->getArgument('public-id'),
                kind: $kind,
                path: (string) $input->getArgument('path'),
            )));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $artwork);
        }

        $kindName = $kind->label();
        $kindLabel = strtolower($kindName);
        $io->success(sprintf(
            'Movie %s set: image %s, %dx%d, %d bytes.',
            $kindLabel,
            $artwork['publicId'],
            $artwork['width'],
            $artwork['height'],
            $artwork['size'],
        ));

        return Command::SUCCESS;
    }
}
