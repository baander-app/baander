<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Console;

use App\Catalog\Application\Command\Movie\UpdateMovieCommand;
use App\Catalog\Interface\Resource\MovieResource;
use App\Shared\Application\Exception\InvalidInputException;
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
 * The CLI counterpart of PATCH /api/movies/{publicId}.
 */
#[AsCommand(
    name: 'app:movie:update',
    description: "Change a movie's metadata.",
)]
final class MovieUpdateCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('public-id', InputArgument::REQUIRED, 'The public ID of the movie')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'The new title')
            ->addOption('year', null, InputOption::VALUE_REQUIRED, 'The new release year')
            ->addOption('summary', null, InputOption::VALUE_REQUIRED, 'The new summary')
            ->addOption('overview', null, InputOption::VALUE_REQUIRED, 'The new overview')
            ->addOption('tagline', null, InputOption::VALUE_REQUIRED, 'The new tagline')
            ->addOption('runtime', null, InputOption::VALUE_REQUIRED, 'The new runtime in minutes')
            ->addOption('rating', null, InputOption::VALUE_REQUIRED, 'The new rating from 0 to 10')
            ->addOption('original-language', null, InputOption::VALUE_REQUIRED, 'The new original language code')
            ->addOption('release-date', null, InputOption::VALUE_REQUIRED, 'The new release date as YYYY-MM-DD')
            ->addOption('clear', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Clear a nullable field; repeat for several fields');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $movie = MovieResource::from($this->support->dispatch(new UpdateMovieCommand(
                publicId: (string) $input->getArgument('public-id'),
                title: AdminCommandSupport::stringOption($input, 'title'),
                year: AdminCommandSupport::integerOption($input, 'year'),
                summary: AdminCommandSupport::stringOption($input, 'summary'),
                overview: AdminCommandSupport::stringOption($input, 'overview'),
                tagline: AdminCommandSupport::stringOption($input, 'tagline'),
                runtime: AdminCommandSupport::integerOption($input, 'runtime'),
                rating: self::floatOption($input, 'rating'),
                originalLanguage: AdminCommandSupport::stringOption($input, 'original-language'),
                releaseDate: AdminCommandSupport::stringOption($input, 'release-date'),
                clearFields: self::stringListOption($input, 'clear'),
            )));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $movie);
        }

        sprintf('Movie "%s" (%s) updated.', $movie['title'], $movie['publicId']) |> TerminalText::clean(...) |> $io->success(...);

        return Command::SUCCESS;
    }

    private static function floatOption(InputInterface $input, string $name): ?float
    {
        $value = AdminCommandSupport::stringOption($input, $name);
        if ($value === null) {
            return null;
        }
        if (!is_numeric($value)) {
            throw new InvalidInputException(sprintf('--%s must be a number.', $name));
        }

        return (float) $value;
    }

    /**
     * @return list<string>|null
     */
    private static function stringListOption(InputInterface $input, string $name): ?array
    {
        $value = $input->getOption($name);
        if (!is_array($value) || $value === []) {
            return null;
        }

        return array_values(array_map(static fn (mixed $item): string => (string) $item, $value));
    }
}
