<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Console;

use App\Shared\Interface\Console\TerminalText;
use App\Transcode\Application\Port\PagePictureCacheInterface;
use App\Transcode\Application\Port\PreparedBookCacheInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:reading:page-cache', description: 'Show how much the pictures of magazine pages and the prepared books take, or delete them')]
final class PagePictureCacheCommand extends Command
{
    public function __construct(private readonly PagePictureCacheInterface $pages, private readonly PreparedBookCacheInterface $books)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('clear', null, InputOption::VALUE_NONE, 'Delete every picture and every prepared book; each is made again when somebody opens it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ($input->getOption('clear') === true) {
            [$pages, $books] = [$this->pages->clear(), $this->books->clear()];
            $io->success(sprintf('Deleted %s and %s.', self::describe($pages->pages, 'page', $pages->bytes), self::describe($books->books, 'book', $books->bytes)));

            return Command::SUCCESS;
        }
        [$pages, $books] = [$this->pages->usage(), $this->books->usage()];
        $caches = [[$pages->pages, 'page', $pages], [$books->books, 'book', $books]];
        foreach ($caches as [$count, $noun, $usage]) {
            sprintf('The cache holds %s of at most %d GiB.', self::describe($count, $noun, $usage->bytes), $usage->limitBytes / 1024 ** 3)
                |> TerminalText::literal(...)
                |> $io->writeln(...);
        }

        return Command::SUCCESS;
    }

    private static function describe(int $count, string $noun, int $bytes): string
    {
        return sprintf('%d %s%s with %.1f MiB', $count, $noun, $count === 1 ? '' : 's', $bytes / 1024 ** 2);
    }
}
