<?php

declare(strict_types=1);

namespace App\Command\Dev;

use App\Shared\Interface\Console\TerminalText;
use Baander\Core\EnvironmentVariable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Process\Process;

#[AsCommand(
    name: 'app:dev:setup',
    description: 'Bootstrap development environment: run migrations, generate OAuth keys, seed OAuth clients, create dev users.',
)]
final class SetupCommand extends Command
{
    public function __construct(
        private readonly KernelInterface $kernel,
        private readonly Filesystem $filesystem,
        private readonly string $projectDir,
        #[Autowire(param: 'kernel.environment')]
        private readonly string $environment,
        #[Autowire(env: 'bool:default::' . EnvironmentVariable::BAANDER_DEVELOPMENT_INSTANCE)]
        private readonly bool $developmentInstance,
        #[Autowire('%env(resolve:OAUTH_PRIVATE_KEY_PATH)%')]
        private readonly string $privateKeyPath = '',
        #[Autowire('%env(resolve:OAUTH_PUBLIC_KEY_PATH)%')]
        private readonly string $publicKeyPath = '',
        #[Autowire(param: 'auth.access_token.signing')]
        private readonly string $accessTokenSigning = 'hmac',
        #[Autowire(param: 'auth.access_token.secret_path')]
        private readonly string $accessTokenSecretPath = '',
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('origin', null, InputOption::VALUE_REQUIRED, 'Instance origin for a newly created OAuth client', 'https://baander.test')
            ->addOption('fresh', 'f', InputOption::VALUE_NONE, 'Drop all tables and clear cache before setup')
            ->addOption('skip-keys', 'k', InputOption::VALUE_NONE, 'Skip OAuth key generation')
            ->setHelp('This command bootstraps the development environment.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($this->environment !== 'dev' && !$this->developmentInstance) {
            $io->getErrorStyle()->error(sprintf(
                '%s runs only in the dev environment or on a development instance (%s=1); it can drop the database and creates accounts with public passwords.',
                $this->getName(),
                EnvironmentVariable::BAANDER_DEVELOPMENT_INSTANCE,
            ));

            return Command::FAILURE;
        }

        $fresh = $input->getOption('fresh');
        $skipKeys = $input->getOption('skip-keys');

        $io->title('Baander Development Setup');

        if ($fresh) {
            $io->section('Fresh Install');
            $io->text('Dropping tables and clearing cache...');

            if (!$this->runConsole($io, ['doctrine:schema:drop', '--force', '--full-database'])) {
                return Command::FAILURE;
            }
            $this->clearCache($io);
        }

        if (!$skipKeys) {
            try {
                $skipKeys = $this->accessTokenSigning === 'rsa' ? $this->existingKeysMatch() : $this->existingSecret();
            } catch (\RuntimeException $error) {
                $io->error(TerminalText::clean($error->getMessage()));

                return Command::FAILURE;
            }
        }

        $io->section('Database Migrations');
        if (!$this->runConsole($io, ['doctrine:migrations:migrate', '--no-interaction'])) {
            return Command::FAILURE;
        }

        if (!$skipKeys) {
            $io->section('OAuth Keys');
            if (!$this->runConsole($io, ['app:oauth:generate-keys', '--no-interaction'])) {
                return Command::FAILURE;
            }
        }

        $io->section('OAuth Clients');
        if (!$this->runConsole($io, ['app:auth:setup-clients', '--origin=' . $input->getOption('origin'), '--no-interaction'])) {
            return Command::FAILURE;
        }

        $io->section('Dev Users');
        if (!$this->runConsole($io, ['app:dev:create-users', '--no-interaction'])) {
            return Command::FAILURE;
        }

        $io->success('Development environment setup complete!');
        $io->text([
            '  Email              Password   Roles',
            '  admin@baander.test admin      ROLE_ADMIN, ROLE_SUPER_ADMIN',
            '  user@baander.test  user       ROLE_USER',
        ]);

        return Command::SUCCESS;
    }

    /**
     * Run another console command as an isolated subprocess.
     *
     * Subprocesses boot a fresh kernel, so they are immune to the cache-clear
     * performed by --fresh — which deletes compiled container classes that the
     * parent process has already loaded.
     * @param list<string> $args
     */
    private function runConsole(SymfonyStyle $io, array $args): bool
    {
        $process = new Process(['php', 'bin/console', ...$args], $this->projectDir);
        $process->run();

        if (!$process->isSuccessful()) {
            sprintf('Command failed: %s', implode(' ', $args)) |> $io->error(...);
            $io->text(TerminalText::literal($process->getErrorOutput() ?: $process->getOutput()));

            return false;
        }

        sprintf('<info>✓</info> %s', implode(' ', $args) |> TerminalText::literal(...)) |> $io->text(...);

        return true;
    }

    /** Whether the access token secret file exists; the secret is created when it does not. */
    private function existingSecret(): bool
    {
        $path = $this->accessTokenSecretPath !== '' ? $this->accessTokenSecretPath : $this->projectDir . '/config/secrets/oauth/access-token.secret';
        if (!file_exists($path) && !is_link($path)) {
            return false;
        }
        if (!is_file($path) || is_link($path)) {
            throw new \RuntimeException('OAuth initialization requires the access token secret to be a regular file. Preserve it and reconcile it before resuming.');
        }

        return true;
    }

    /** Whether a matching RSA key pair exists; the pair is created when neither file does. */
    private function existingKeysMatch(): bool
    {
        $privatePath = $this->privateKeyPath !== '' ? $this->privateKeyPath : $this->projectDir . '/config/secrets/oauth/private.key';
        $publicPath = $this->publicKeyPath !== '' ? $this->publicKeyPath : $this->projectDir . '/config/secrets/oauth/public.key';
        $privateExists = file_exists($privatePath) || is_link($privatePath);
        $publicExists = file_exists($publicPath) || is_link($publicPath);
        if (!$privateExists && !$publicExists) {
            return false;
        }
        if (!$privateExists || !$publicExists || is_link($privatePath) || is_link($publicPath)) {
            throw new \RuntimeException('OAuth initialization requires a complete regular key pair. Preserve the existing files and reconcile them before resuming.');
        }
        $privatePem = file_get_contents($privatePath);
        $publicPem = file_get_contents($publicPath);
        $private = $privatePem === false ? false : openssl_pkey_get_private($privatePem);
        $public = $publicPem === false ? false : openssl_pkey_get_public($publicPem);
        if ($private === false || $public === false
            || !openssl_sign('OAuth initialization key pair', $signature, $private, OPENSSL_ALGO_SHA256)
            || openssl_verify('OAuth initialization key pair', $signature, $public, OPENSSL_ALGO_SHA256) !== 1
        ) {
            throw new \RuntimeException('Existing OAuth keys do not form a matching pair. Preserve them and reconcile initialization.');
        }

        return true;
    }

    private function clearCache(SymfonyStyle $io): void
    {
        $cacheDir = $this->kernel->getCacheDir();
        $this->filesystem->remove($cacheDir);
        $io->text(sprintf('<info>✓</info> Cache cleared: %s', TerminalText::literal($cacheDir)));
    }
}
