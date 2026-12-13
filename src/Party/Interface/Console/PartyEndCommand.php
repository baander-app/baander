<?php

declare(strict_types=1);

namespace App\Party\Interface\Console;

use App\Party\Application\Command\EndPartySessionCommand;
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
 * The CLI counterpart of DELETE /api/admin/parties/{publicId}: ends the party as an administrator,
 * with the full authority of the shell. The members hear of it through the party room reconciler
 * of the running web server. The API answers 204, so with `--json` the command prints nothing.
 */
#[AsCommand(
    name: 'app:party:end',
    description: 'End a party as an administrator, whoever hosts it.',
)]
final class PartyEndCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
        private readonly PartyOversight $oversight,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('party', InputArgument::REQUIRED, 'The party\'s public ID, as app:party:list prints it');
        AdminCommandSupport::addForceOption($this);
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $publicId = PartyConsoleText::publicId($input->getArgument('party'), 'The party ID');
            $partyId = $this->oversight->partyId($publicId);
        } catch (Throwable $failure) {
            return AdminCommandSupport::fail($io, $failure);
        }

        $refused = AdminCommandSupport::confirm($input, $io, sprintf('End party %s for every member?', $publicId->toString()));
        if ($refused !== null) {
            return $refused;
        }

        try {
            $this->support->dispatch(new EndPartySessionCommand($partyId, null, byAdministrator: true));
        } catch (Throwable $failure) {
            return AdminCommandSupport::fail($io, $failure);
        }

        if (!AdminCommandSupport::wantsJson($input)) {
            $io->success(sprintf('Party %s has ended.', $publicId->toString()));
        }

        return Command::SUCCESS;
    }
}
