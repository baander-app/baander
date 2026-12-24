<?php

declare(strict_types=1);

namespace App\Auth\Interface\Console;

use App\Auth\Application\Command\User\CreateUserCommand;
use App\Auth\Application\Exception\EmailAddressInUseException;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Domain\Model\Email;
use App\Shared\Interface\Console\TerminalText;
use Baander\Core\EnvironmentVariable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Creates the standard dev users (admin + user).
 *
 * Runs as an isolated subprocess from app:dev:setup so that the Messenger bus
 * and compiled container are booted fresh — avoiding corruption when dev:setup
 * clears the cache mid-run (--fresh). Safe to run repeatedly: existing users
 * are skipped.
 */
#[AsCommand(
    name: 'app:dev:create-users',
    description: 'Create the standard development users.',
)]
final class CreateUsersCommand extends Command
{
    private const DEV_USERS = [
        [
            'email' => 'admin@baander.test',
            'name' => 'Admin User',
            'password' => 'admin',
            'roles' => ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        ],
        [
            'email' => 'user@baander.test',
            'name' => 'Test User',
            'password' => 'user',
            'roles' => ['ROLE_USER'],
        ],
    ];

    public function __construct(
        private readonly MessageBusInterface $bus,
        #[Autowire(param: 'kernel.environment')]
        private readonly string $environment,
        #[Autowire(env: 'bool:default::' . EnvironmentVariable::BAANDER_DEVELOPMENT_INSTANCE)]
        private readonly bool $developmentInstance,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($this->environment !== 'dev' && !$this->developmentInstance) {
            $io->getErrorStyle()->error(sprintf(
                '%s runs only in the dev environment or on a development instance (%s=1); its accounts have public passwords.',
                $this->getName(),
                EnvironmentVariable::BAANDER_DEVELOPMENT_INSTANCE,
            ));

            return Command::FAILURE;
        }

        foreach (self::DEV_USERS as $user) {
            try {
                $this->bus->dispatch(new CreateUserCommand(
                    Email::fromString($user['email']),
                    $user['name'],
                    $user['password'],
                    $user['roles'],
                ));
                $io->text(sprintf('<info>✓</info> Created user: %s', $user['email']));
            } catch (\RuntimeException $e) {
                if (HandlerFailure::cause($e) instanceof EmailAddressInUseException) {
                    $io->text(sprintf('<comment>•</comment> User exists: %s', $user['email']));
                } else {
                    $io->error(sprintf('Failed to create user %s: %s', $user['email'], TerminalText::clean($e->getMessage())));

                    return Command::FAILURE;
                }
            }
        }

        $io->table(['Email', 'Password', 'Roles'], array_map(
            fn ($u) => [$u['email'], $u['password'], implode(', ', $u['roles'])],
            self::DEV_USERS,
        ));

        return Command::SUCCESS;
    }
}
