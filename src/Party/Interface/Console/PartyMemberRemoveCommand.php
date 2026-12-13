<?php

declare(strict_types=1);

namespace App\Party\Interface\Console;

use App\Party\Application\Command\RemovePartyMemberCommand;
use App\Party\Application\Service\PartyOversight;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * The CLI counterpart of DELETE /api/admin/parties/{publicId}/members/{userPublicId}: removes the
 * user as an administrator, with the full authority of the shell, and bars them from the party for
 * good. The user hears of it through the party room reconciler of the running web server. The API
 * answers 204, so with `--json` the command prints nothing.
 */
#[AsCommand(
    name: 'app:party:member:remove',
    description: 'Remove a user from a party as an administrator and keep them out of it.',
)]
final class PartyMemberRemoveCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
        private readonly PartyOversight $oversight,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('party', InputArgument::REQUIRED, 'The party\'s public ID, as app:party:list prints it')
            ->addArgument('user', InputArgument::REQUIRED, 'The user\'s public ID, as app:party:show prints it');
        AdminCommandSupport::addForceOption($this);
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $party = PartyConsoleText::publicId($input->getArgument('party'), 'The party ID');
            $user = PartyConsoleText::publicId($input->getArgument('user'), 'The user ID');
            $partyId = $this->oversight->partyId($party);
        } catch (Throwable $failure) {
            return AdminCommandSupport::fail($io, $failure);
        }

        $question = sprintf('Remove user %s from party %s? No host can let them back in.', $user->toString(), $party->toString());
        $refused = AdminCommandSupport::confirm($input, $io, $question);
        if ($refused !== null) {
            return $refused;
        }

        try {
            $this->support->dispatch(new RemovePartyMemberCommand($partyId, null, $user, byAdministrator: true));
        } catch (Throwable $failure) {
            return AdminCommandSupport::fail($io, $failure);
        }

        if (!AdminCommandSupport::wantsJson($input)) {
            $io->success(sprintf('User %s is not a member of party %s any more.', $user->toString(), $party->toString()));
        }

        return Command::SUCCESS;
    }
}
