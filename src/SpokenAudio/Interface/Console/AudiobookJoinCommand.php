<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\SpokenAudio\Application\Command\JoinBooksCommand;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Port\AudiobookCatalogReadInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of POST /api/admin/audiobooks/{publicId}/join. */
#[AsCommand(
    name: 'app:audiobook:join',
    description: 'Join two audiobooks that are one.',
)]
final class AudiobookJoinCommand extends Command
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
            ->addArgument('book', InputArgument::REQUIRED, 'The public ID of the audiobook that stays')
            ->addArgument('joined', InputArgument::REQUIRED, 'The public ID of the audiobook to join into it and remove');
        AdminCommandSupport::addForceOption($this);
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $book = AdminCommandSupport::publicId($input->getArgument('book'), 'The audiobook');
            $joined = AdminCommandSupport::publicId($input->getArgument('joined'), 'The joined audiobook');
            $refused = AdminCommandSupport::confirm($input, $io, sprintf(
                'Join %s into %s? Its files move, and it is removed.',
                $this->name($joined),
                $this->name($book),
            ));
            if ($refused !== null) {
                return $refused;
            }
            $this->support->dispatch(new JoinBooksCommand($book, $joined));

            return AudiobookConsole::book($input, $io, $this->catalog, $book);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    private function name(PublicId $id): string
    {
        $book = $this->catalog->book($id) ?? throw AudiobookNotFoundException::book($id);

        return sprintf('"%s" (%s)', $book->summary->facts->title, $id->toString());
    }
}
