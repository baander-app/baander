<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Console;

use App\Catalog\Application\Query\Intro\InspectSeasonIntroQuery;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'app:season:intro:show', description: 'Inspect the episode editions and intro decisions in a season.')]
final class SeasonIntroShowCommand extends Command
{
    public function __construct(private readonly AdminCommandSupport $support)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('library', InputArgument::REQUIRED, 'Library public ID or slug')
            ->addArgument('season', InputArgument::REQUIRED, 'Season public ID from app:library:intro');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $message = new InspectSeasonIntroQuery((string) $input->getArgument('library'), (string) $input->getArgument('season'));
            $result = $this->support->dispatch($message);
        } catch (Throwable $error) {
            return AdminCommandSupport::fail($io, $error);
        }

        return AdminCommandSupport::json($io, $result);
    }
}
