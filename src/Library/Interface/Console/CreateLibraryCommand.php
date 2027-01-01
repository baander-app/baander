<?php

declare(strict_types=1);

namespace App\Library\Interface\Console;

use App\Library\Application\Command\CreateLibraryCommand as CreateLibraryCommandMessage;
use App\Library\Interface\Resource\LibraryResource;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of POST /api/libraries. */
#[AsCommand(
    name: 'app:library:create',
    description: 'Create a new media library.',
)]
final class CreateLibraryCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Library name')
            ->addArgument('path', InputArgument::REQUIRED, 'Absolute path to the media directory; left out with --kept')
            ->addArgument('type', InputArgument::OPTIONAL, 'Library type: music, podcast, audiobook, movie, tv_show, publication or book')
            ->addOption('kept', null, InputOption::VALUE_NONE, 'Let Bånder get the files itself and keep them in a folder that it makes; the type podcast then follows the name')
            ->addOption('filesystem-type', null, InputOption::VALUE_REQUIRED, 'Filesystem backend', 'local')
            ->addOption('slug', 's', InputOption::VALUE_REQUIRED, 'URL-friendly slug (generated from the name if omitted)')
            ->addOption('sort-order', null, InputOption::VALUE_REQUIRED, 'Sort order', '0');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $slug = $input->getOption('slug');
        $kept = $input->getOption('kept') === true;

        try {
            [$path, $type] = self::pathAndType($input, $kept);
            $library = LibraryResource::from($this->support->dispatch(new CreateLibraryCommandMessage(
                name: (string) $input->getArgument('name'),
                path: $path,
                type: $type,
                filesystemType: (string) $input->getOption('filesystem-type'),
                slug: is_string($slug) ? $slug : null,
                sortOrder: AdminCommandSupport::integerOption($input, 'sort-order') ?? 0,
                kept: $kept,
            )));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $library);
        }

        $io->success('Library created successfully.');
        LibraryTable::details($io, $library);
        $io->note('No user was granted access to the library, so nobody receives its scan-completed notifications. Admins still see and manage it.');

        return Command::SUCCESS;
    }

    /**
     * With --kept no path stands before the type, so the type arrives as the argument `path`.
     *
     * @return array{?string, string}
     */
    private static function pathAndType(InputInterface $input, bool $kept): array
    {
        $first = (string) $input->getArgument('path');
        $second = $input->getArgument('type');

        return match (true) {
            $second !== null => [$first, (string) $second],
            $kept => [null, $first],
            default => throw new InvalidInputException('Give the path of the folder and the type of the library.'),
        };
    }
}
