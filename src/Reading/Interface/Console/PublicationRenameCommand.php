<?php

declare(strict_types=1);

namespace App\Reading\Interface\Console;

use App\Reading\Application\Command\RenamePublicationCommand;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Interface\Resource\PublicationResource;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use Locale;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of PATCH /api/admin/reading/publications/{publicId}. */
#[AsCommand(
    name: 'app:reading:publication:rename',
    description: 'Rename a publication, or set the direction it is read in or its language, for good.',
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
            ->addArgument('title', InputArgument::OPTIONAL, 'The new title; without it the publication keeps its own')
            ->addOption('right-to-left', null, InputOption::VALUE_NONE, 'It is read from right to left')
            ->addOption('left-to-right', null, InputOption::VALUE_NONE, 'It is read from left to right')
            ->addOption('language', null, InputOption::VALUE_REQUIRED, 'The language of its pages as a code of two letters, such as da; an empty value lets the server find it');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $id = AdminCommandSupport::publicId($input->getArgument('publication'), 'The publication');
            $title = $input->getArgument('title');
            $rightToLeft = self::direction($input);
            $language = AdminCommandSupport::stringOption($input, 'language');
            $this->support->dispatch(new RenamePublicationCommand($id, $title === null ? null : (string) $title, $rightToLeft, $language));
            $publication = $this->catalog->publication($id, LibraryReadScope::unrestricted(), member: null, administered: true)
                ?? throw ReadingNotFoundException::publication($id);
            if (AdminCommandSupport::wantsJson($input)) {
                return AdminCommandSupport::json($io, PublicationResource::from($publication));
            }
            $lines = array_filter([
                $title === null ? null : sprintf('The publication is now called "%s".', $publication->title),
                $rightToLeft === null ? null : sprintf('"%s" is now read from %s.', $publication->title, $publication->isRightToLeft ? 'right to left' : 'left to right'),
                match ($language) {
                    null => null,
                    '' => sprintf('The workers look for the language of "%s".', $publication->title),
                    default => sprintf('The language of "%s" is now %s.', $publication->title, Locale::getDisplayLanguage($language, 'en')),
                },
            ]);
            array_map(TerminalText::clean(...), $lines) |> array_values(...) |> $io->success(...);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    /** @return bool|null whether the publication is read from right to left; null when neither option is given */
    private static function direction(InputInterface $input): ?bool
    {
        $rightToLeft = $input->getOption('right-to-left') === true;
        $leftToRight = $input->getOption('left-to-right') === true;
        if ($rightToLeft && $leftToRight) {
            throw new InvalidInputException('Give either --right-to-left or --left-to-right.');
        }

        return $rightToLeft || $leftToRight ? $rightToLeft : null;
    }
}
