<?php

declare(strict_types=1);

namespace App\Reading\Interface\Console;

use App\Reading\Application\Command\JoinIssuesCommand;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Interface\Resource\IssueSummaryResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of POST /api/admin/reading/issues/{publicId}/join. */
#[AsCommand(
    name: 'app:reading:issue:join',
    description: 'Join two issues that are one, with their files, reading positions and bookmarks.',
)]
final class IssueJoinCommand extends Command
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
            ->addArgument('issue', InputArgument::REQUIRED, 'The public ID of the issue that stays')
            ->addArgument('joined', InputArgument::REQUIRED, 'The public ID of the issue to join into it and remove');
        AdminCommandSupport::addForceOption($this);
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $issue = AdminCommandSupport::publicId($input->getArgument('issue'), 'The issue');
            $joined = AdminCommandSupport::publicId($input->getArgument('joined'), 'The joined issue');
            $refused = AdminCommandSupport::confirm($input, $io, sprintf(
                'Join %s into %s? Its files, reading positions and bookmarks move, and it is removed.',
                $this->name($joined),
                $this->name($issue),
            ));
            if ($refused !== null) {
                return $refused;
            }
            $this->support->dispatch(new JoinIssuesCommand($issue, $joined));

            return ReadingConsole::issue($input, $io, $this->catalog, $issue);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    private function name(PublicId $id): string
    {
        $issue = $this->catalog->issue($id, LibraryReadScope::unrestricted(), member: null, administered: true)
            ?? throw ReadingNotFoundException::issue($id);

        return sprintf(
            '"%s, %s" (%s)',
            $issue->summary->publicationTitle,
            IssueSummaryResource::from($issue->summary) |> ReadingConsole::designation(...),
            $id->toString(),
        );
    }
}
