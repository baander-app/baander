<?php

declare(strict_types=1);

namespace App\Download\Interface\Console;

use App\Download\Application\Service\AdminDownloadListing;
use App\Download\Interface\Resource\AdminDownloadResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of GET /api/admin/downloads. */
#[AsCommand(
    name: 'app:download:list',
    description: 'List every member\'s downloads with their holder, title, device, state, reason, size and age, and the download storage in use.',
)]
final class DownloadListCommand extends Command
{
    public function __construct(
        private readonly AdminDownloadListing $listing,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $overview = $this->listing->overview();
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        if (!AdminCommandSupport::wantsJson($input)) {
            $io->text(TerminalText::literal(sprintf(
                'Download storage: %s of %s in use. Files already on devices stay there.',
                DownloadConsoleText::size($overview->storageInUseBytes),
                DownloadConsoleText::size($overview->storageLimitBytes),
            )));
        }

        return AdminCommandSupport::list(
            $input,
            $io,
            AdminDownloadResource::collection($overview->downloads),
            ['Download', 'Holder', 'Title', 'Device', 'State', 'Reason', 'Size', 'Age'],
            static fn (array $download): array => [
                $download['id'],
                $download['userName'] === null ? '-' : sprintf('%s (%s)', $download['userName'], $download['userId']),
                $download['title'] ?? '-',
                $download['device'],
                $download['state'],
                $download['reason'] ?? '-',
                DownloadConsoleText::size($download['sizeBytes']),
                DownloadConsoleText::age($download['ageSeconds']),
            ],
            'No downloads found.',
        );
    }
}
