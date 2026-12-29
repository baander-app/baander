<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Console;

use App\Shared\Interface\Console\TerminalText;
use App\Transcode\Application\DTO\PagePictureCacheUsage;
use App\Transcode\Application\Port\PagePictureCacheInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:reading:page-cache', description: 'Show how much the pictures of magazine pages take, or delete them')]
final class PagePictureCacheCommand extends Command
{
    public function __construct(private readonly PagePictureCacheInterface $cache)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('clear', null, InputOption::VALUE_NONE, 'Delete every picture; a page is drawn again when somebody opens it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ($input->getOption('clear') === true) {
            $io->success('Deleted ' . self::describe($this->cache->clear()) . '.');

            return Command::SUCCESS;
        }
        $usage = $this->cache->usage();
        sprintf('The cache holds %s of at most %d GiB.', self::describe($usage), $usage->limitBytes / 1024 ** 3)
            |> TerminalText::literal(...)
            |> $io->writeln(...);

        return Command::SUCCESS;
    }

    private static function describe(PagePictureCacheUsage $usage): string
    {
        return sprintf('%d page%s with %.1f MiB', $usage->pages, $usage->pages === 1 ? '' : 's', $usage->bytes / 1024 ** 2);
    }
}
