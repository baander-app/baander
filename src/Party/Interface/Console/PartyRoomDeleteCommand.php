<?php

declare(strict_types=1);

namespace App\Party\Interface\Console;

use App\Party\Application\Command\DeletePartyRoomCommand;
use App\Party\Application\Service\PartyRoomViews;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * The CLI counterpart of DELETE /api/admin/party-rooms/{publicId}: deletes the room as an
 * administrator, with the full authority of the shell. The API answers 204, so with `--json` the
 * command prints nothing.
 */
#[AsCommand(
    name: 'app:party:room:delete',
    description: 'Delete a party room as an administrator, with its remembered people and its ended parties.',
)]
final class PartyRoomDeleteCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
        private readonly PartyRoomViews $views,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('room', InputArgument::REQUIRED, 'The room\'s public ID, as app:party:room:list prints it');
        AdminCommandSupport::addForceOption($this);
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $room = PartyConsoleText::publicId($input->getArgument('room'), 'The room ID') |> $this->views->named(...);
        } catch (Throwable $failure) {
            return AdminCommandSupport::fail($io, $failure);
        }

        $refused = AdminCommandSupport::confirm($input, $io, sprintf('Delete party room %s with its recaps?', $room->publicId->toString()));
        if ($refused !== null) {
            return $refused;
        }

        try {
            $this->support->dispatch(new DeletePartyRoomCommand($room->publicId, null, byAdministrator: true));
        } catch (Throwable $failure) {
            return AdminCommandSupport::fail($io, $failure);
        }

        if (!AdminCommandSupport::wantsJson($input)) {
            $io->success(sprintf('Party room %s is deleted.', $room->publicId->toString()));
        }

        return Command::SUCCESS;
    }
}
