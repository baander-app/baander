<?php

declare(strict_types=1);

namespace App\Auth\Interface\Console;

use App\Auth\Application\Port\SubsonicCredentialAdministrationInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Interface\Console\TerminalText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'app:subsonic:password',
    description: 'Set or clear an account\'s password for the Subsonic-compatible API.',
)]
final class SubsonicPasswordCommand extends Command
{
    /** @var resource */
    private mixed $stdin;

    /**
     * @param resource $stdin Stream to read the password from when --password is used
     */
    public function __construct(
        private readonly SubsonicCredentialAdministrationInterface $credentials,
        mixed $stdin = STDIN,
    ) {
        parent::__construct();
        $this->stdin = $stdin;
    }

    protected function configure(): void
    {
        $this
            ->addArgument('user', InputArgument::REQUIRED, 'Account email address or public ID')
            ->addOption('password', null, InputOption::VALUE_NONE, 'Read the password from standard input instead of prompting')
            ->addOption('clear', null, InputOption::VALUE_NONE, 'Remove the account\'s Subsonic password');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $prompts = $io->getErrorStyle();
        $user = (string) $input->getArgument('user');

        try {
            if ($input->getOption('clear') === true) {
                if ($input->getOption('password') === true) {
                    throw new InvalidInputException('Use either --clear or --password, not both.');
                }
                $result = $this->credentials->clearPassword($user);
                $io->success($result['removed']
                    ? 'Subsonic password cleared for ' . TerminalText::clean($result['email']) . '.'
                    : 'No Subsonic password was set for ' . TerminalText::clean($result['email']) . '.');

                return Command::SUCCESS;
            }

            $password = $this->password($input, $prompts);
            $result = $this->credentials->setPassword($user, $password);
            $io->success('Subsonic password set for ' . TerminalText::clean($result['email']) . '.');

            return Command::SUCCESS;
        } catch (InvalidInputException $error) {
            $prompts->error(TerminalText::clean($error->getMessage()));

            return Command::INVALID;
        } catch (NotFoundException $error) {
            $prompts->error(TerminalText::clean($error->getMessage()));

            return Command::FAILURE;
        } catch (Throwable $error) {
            $prompts->error(TerminalText::clean($error->getMessage()));

            return Command::FAILURE;
        }
    }

    private function password(InputInterface $input, SymfonyStyle $prompts): string
    {
        if ($input->getOption('password') === true) {
            $password = $this->readPasswordFromStream($this->stdin);
            if ($password === '') {
                throw new InvalidInputException('No password provided via standard input.');
            }

            return $password;
        }

        $password = (string) $prompts->askHidden('Subsonic password');
        if ($password === '') {
            throw new InvalidInputException('Password is required.');
        }

        return $password;
    }

    /** @param resource $stream */
    private function readPasswordFromStream(mixed $stream): string
    {
        $input = '';
        while (($line = fgets($stream)) !== false) {
            $input .= $line;
        }

        return trim($input);
    }
}
