<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Console;

use App\Catalog\Application\Command\Intro\UpdateIntroSettingsCommand;
use App\Catalog\Application\Query\Intro\ReadIntroSettingsQuery;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'app:library:intro', description: 'Read or change intro analysis for a TV library.')]
final class LibraryIntroCommand extends Command
{
    public function __construct(private readonly AdminCommandSupport $support)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('library', InputArgument::REQUIRED, 'Library public ID or slug')
            ->addOption('enabled', null, InputOption::VALUE_REQUIRED, 'Enable analysis: true or false');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $enabled = AdminCommandSupport::stringOption($input, 'enabled');
            if ($enabled !== null && !in_array($enabled, ['true', 'false'], true)) {
                throw new InvalidInputException('The enabled option must be true or false.');
            }
            $library = (string) $input->getArgument('library');
            $message = $enabled === null
                ? new ReadIntroSettingsQuery($library)
                : new UpdateIntroSettingsCommand($library, $enabled === 'true');
            $result = $this->support->dispatch($message);
        } catch (Throwable $error) {
            return AdminCommandSupport::fail($io, $error);
        }

        return AdminCommandSupport::json($io, $result);
    }
}
