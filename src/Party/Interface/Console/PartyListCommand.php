<?php

declare(strict_types=1);

namespace App\Party\Interface\Console;

use App\Party\Application\Service\PartyOversight;
use App\Party\Interface\Resource\PartyOverviewResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** The CLI counterpart of GET /api/admin/parties. The reads take no part in the parties. */
#[AsCommand(
    name: 'app:party:list',
    description: 'List the running parties with their hosts, rooms, current items, members, running time and transcode slots in use.',
)]
final class PartyListCommand extends Command
{
    public function __construct(
        private readonly PartyOversight $oversight,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return AdminCommandSupport::list(
            $input,
            new SymfonyStyle($input, $output),
            PartyOverviewResource::collection($this->oversight->runningParties()),
            ['Party', 'Kind', 'Host', 'Room', 'Playing', 'Members', 'Running', 'Slots in use'],
            static fn (array $party): array => [
                $party['publicId'],
                $party['kind'],
                $party['hostName'] ?? '-',
                $party['roomName'] ?? '-',
                PartyConsoleText::item($party['currentItem']),
                sprintf('%d of %d', count($party['members']), $party['maxMembers']),
                PartyConsoleText::duration($party['runningSeconds']),
                $party['transcodeSlotsInUse'],
            ],
            'No party is running.',
        );
    }
}
