<?php

declare(strict_types=1);

namespace App\Party\Interface\Console;

use App\Party\Application\Service\PartyOversight;
use App\Party\Interface\Resource\PartyOverviewResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of GET /api/admin/parties/{publicId}. The read takes no part in the party. */
#[AsCommand(
    name: 'app:party:show',
    description: 'Show one party, running or ended, with its members and the transcode slots they hold.',
)]
final class PartyShowCommand extends Command
{
    public function __construct(
        private readonly PartyOversight $oversight,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('party', InputArgument::REQUIRED, 'The party\'s public ID, as app:party:list prints it');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $party = PartyConsoleText::publicId($input->getArgument('party'), 'The party ID')
                |> $this->oversight->party(...)
                |> PartyOverviewResource::from(...);
        } catch (Throwable $failure) {
            return AdminCommandSupport::fail($io, $failure);
        }

        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $party);
        }

        $io->definitionList(
            ['Party' => TerminalText::literal($party['publicId'])],
            ['Kind' => TerminalText::literal($party['kind'])],
            ['Host' => PartyConsoleText::host($party) |> TerminalText::literal(...)],
            ['Room' => PartyConsoleText::room($party) |> TerminalText::literal(...)],
            ['Playing' => PartyConsoleText::item($party['currentItem']) |> TerminalText::literal(...)],
            ['Playback' => TerminalText::literal($party['playbackState'])],
            ['Started' => TerminalText::literal($party['startedAt'])],
            ['Ended' => PartyConsoleText::ended($party) |> TerminalText::literal(...)],
            ['Running' => PartyConsoleText::duration($party['runningSeconds']) |> TerminalText::literal(...)],
            ['Members' => sprintf('%d of %d', count($party['members']), $party['maxMembers']) |> TerminalText::literal(...)],
            ['Slots in use' => TerminalText::literal((string) $party['transcodeSlotsInUse'])],
        );
        if ($party['members'] !== []) {
            $rows = array_map(
                static fn (array $member): array => [$member['name'], $member['userId'], $member['role'], $member['state'], $member['joinedAt']],
                $party['members'],
            );
            $io->table(['Member', 'User', 'Role', 'State', 'Joined'], TerminalText::literalRows($rows));
        }

        return Command::SUCCESS;
    }
}
