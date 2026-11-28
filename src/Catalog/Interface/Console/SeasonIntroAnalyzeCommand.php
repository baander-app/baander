<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Console;

use App\Catalog\Application\Command\Intro\RequestSeasonIntroCommand;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'app:season:intro:analyze', description: 'Analyze a TV season inline, or queue it for a worker.')]
final class SeasonIntroAnalyzeCommand extends Command
{
    public function __construct(private readonly AdminCommandSupport $support)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('library', InputArgument::REQUIRED, 'Library public ID or slug')
            ->addArgument('season', InputArgument::REQUIRED, 'Season public ID from app:library:intro')
            ->addOption('queue', null, InputOption::VALUE_NONE, 'Queue analysis instead of running inline');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $message = new RequestSeasonIntroCommand((string) $input->getArgument('library'), (string) $input->getArgument('season'), !$input->getOption('queue'));
            $result = $this->support->dispatch($message);
        } catch (Throwable $error) {
            return AdminCommandSupport::fail($io, $error);
        }

        return AdminCommandSupport::json($io, $result);
    }
}
