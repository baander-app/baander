<?php

declare(strict_types=1);

namespace App\Reading\Interface\Console;

use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Interface\Resource\IssueReviewResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of GET /api/admin/reading/review. */
#[AsCommand(
    name: 'app:reading:review',
    description: 'List PDF files and comics that cannot be read, or whose name does not say which issue they hold.',
)]
final class ReadingReviewCommand extends Command
{
    public function __construct(
        private readonly ReadingCatalogReadInterface $catalog,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        ReadingConsole::addPageOptions($this);
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $reviews = $this->catalog->reviews(ReadingConsole::page($input), member: null);
            $items = IssueReviewResource::collection($reviews->getItems()) |> array_values(...);
            $code = AdminCommandSupport::list(
                $input,
                $io,
                $items,
                ['Reason', 'Publication', 'File', 'Issue', 'Copy'],
                static fn (array $item): array => [
                    $item['reason'],
                    $item['issue']['publication']['title'],
                    $item['copy']['path'],
                    $item['issue']['publicId'],
                    $item['copy']['publicId'],
                ],
                'No file needs a look.',
            );
            ReadingConsole::total($input, $io, count($items), $reviews->getTotal());

            return $code;
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }
}
