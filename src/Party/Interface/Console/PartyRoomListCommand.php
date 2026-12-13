<?php

declare(strict_types=1);

namespace App\Party\Interface\Console;

use App\Party\Application\Service\PartyRoomViews;
use App\Party\Interface\Resource\PartyRoomResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** The CLI counterpart of GET /api/admin/party-rooms. */
#[AsCommand(
    name: 'app:party:room:list',
    description: 'List the party rooms with their owners and the parties running in them.',
)]
final class PartyRoomListCommand extends Command
{
    public function __construct(
        private readonly PartyRoomViews $views,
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
            PartyRoomResource::collection($this->views->all()),
            ['Room', 'Name', 'Owner', 'Running party', 'Created'],
            static fn (array $room): array => [
                $room['publicId'],
                $room['name'],
                sprintf('%s (%s)', $room['ownerName'], $room['ownerUserId']),
                $room['runningPartyId'] ?? '-',
                $room['createdAt'],
            ],
            'No party room exists.',
        );
    }
}
