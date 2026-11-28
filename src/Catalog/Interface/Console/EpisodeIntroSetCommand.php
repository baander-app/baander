<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Console;

use App\Catalog\Application\Command\Intro\SetEpisodeIntroCommand;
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

#[AsCommand(name: 'app:episode:intro:set', description: 'Correct the intro for one episode edition, or record no intro.')]
final class EpisodeIntroSetCommand extends Command
{
    public function __construct(private readonly AdminCommandSupport $support)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('library', InputArgument::REQUIRED, 'Library public ID or slug')
            ->addArgument('season', InputArgument::REQUIRED, 'Season public ID')
            ->addArgument('episode', InputArgument::REQUIRED, 'Episode public ID from app:season:intro:show')
            ->addArgument('placement', InputArgument::REQUIRED, 'File placement public ID from app:season:intro:show')
            ->addOption('no-intro', null, InputOption::VALUE_NONE, 'Record that this edition has no intro')
            ->addOption('start', null, InputOption::VALUE_REQUIRED, 'Start in seconds on the file timeline')
            ->addOption('end', null, InputOption::VALUE_REQUIRED, 'End in seconds on the file timeline');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $message = new SetEpisodeIntroCommand(
                (string) $input->getArgument('library'),
                (string) $input->getArgument('season'),
                (string) $input->getArgument('episode'),
                (string) $input->getArgument('placement'),
                (bool) $input->getOption('no-intro'),
                self::seconds($input, 'start'),
                self::seconds($input, 'end'),
            );
            $result = $this->support->dispatch($message);
        } catch (Throwable $error) {
            return AdminCommandSupport::fail($io, $error);
        }

        return AdminCommandSupport::json($io, $result);
    }

    private static function seconds(InputInterface $input, string $name): ?float
    {
        $value = AdminCommandSupport::stringOption($input, $name);
        if ($value === null) {
            return null;
        }
        if (!is_numeric($value) || !is_finite((float) $value)) {
            throw new InvalidInputException(sprintf('The %s option must be finite seconds.', $name));
        }

        return (float) $value;
    }
}
