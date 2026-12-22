<?php

declare(strict_types=1);

namespace App\Download\Interface\Console;

use App\Download\Application\Command\DiscardDownloadCommand as DiscardDownloadMessage;
use App\Download\Application\DTO\AdminDownloadView;
use App\Download\Interface\Resource\AdminDownloadResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * The CLI counterpart of DELETE /api/admin/downloads/{download}: cancels work in progress or
 * releases the server's copy of a prepared file. The API discards immediately, so the command runs
 * the same message inline; files already on devices stay there.
 */
#[AsCommand(
    name: 'app:download:discard',
    description: 'Discard any member\'s download: cancel its work or release the server\'s copy of its file.',
)]
final class DownloadDiscardCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('download', InputArgument::REQUIRED, 'The download\'s public ID, as app:download:list prints it');
        AdminCommandSupport::addForceOption($this);
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $publicId = DownloadConsoleText::publicId($input->getArgument('download'), 'The download ID');
        } catch (Throwable $failure) {
            return AdminCommandSupport::fail($io, $failure);
        }

        $refused = AdminCommandSupport::confirm($input, $io, sprintf(
            'Discard download %s? Its work is cancelled or the server\'s file is released; files already on devices stay there.',
            $publicId->toString(),
        ));
        if ($refused !== null) {
            return $refused;
        }

        try {
            $view = $this->support->dispatch(new DiscardDownloadMessage($publicId));
        } catch (Throwable $failure) {
            return AdminCommandSupport::fail($io, $failure);
        }
        if (!$view instanceof AdminDownloadView) {
            throw new \LogicException('Discarding a download answers its administrator view.');
        }

        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, AdminDownloadResource::from($view));
        }
        $io->success(sprintf('Download %s is now %s.', $publicId->toString(), $view->download->getDownloadState()->value));

        return Command::SUCCESS;
    }
}
