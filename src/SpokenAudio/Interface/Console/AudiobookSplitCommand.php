<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\SpokenAudio\Application\Command\SplitBookCommand;
use App\SpokenAudio\Application\Port\AudiobookCatalogReadInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of POST /api/admin/audiobooks/{publicId}/split. */
#[AsCommand(
    name: 'app:audiobook:split',
    description: 'Make some files of an audiobook a book of their own.',
)]
final class AudiobookSplitCommand extends Command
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
            ->addArgument('files', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'The public IDs of the files that become a book of their own');
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $split = $this->support->dispatch(new SplitBookCommand(
                AdminCommandSupport::publicId($input->getArgument('book'), 'The audiobook'),
                array_map(static fn (string $file): PublicId => AdminCommandSupport::publicId($file, 'The file'), $input->getArgument('files')) |> array_values(...),
            ));
            assert($split instanceof PublicId);

            return AudiobookConsole::book($input, $io, $this->catalog, $split);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }
}
