<?php

declare(strict_types=1);

namespace App\Auth\Interface\Console;

use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Console\TerminalText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:auth:setup-clients',
    description: 'Create the first-party OAuth client that password and passkey login issue tokens to, and the TV device client.',
)]
final class SetupClientsCommand extends Command
{
    /**
     * Fixed, deterministic public ID for the first-party client.
     *
     * Using a fixed ID means the value in .env (AUTH_SPA_CLIENT_ID) always
     * resolves to a client row, even after a full database reset
     * (app:dev:setup --fresh). It is a 21-char NanoID-compatible string
     * (letters, digits, underscore). The public ID is an identifier, not a secret.
     */
    public const string SPA_PUBLIC_ID = 'baander_dev_spa_00001';

    /**
     * Fixed public ID of the built-in TV device client that a 10-foot box signs in through with the
     * device authorization grant. The box's build carries it as its client_id; the client is public,
     * so the ID alone identifies it, and every installation has the same one.
     */
    public const string TV_DEVICE_PUBLIC_ID = 'baander_tv_device_001';

    /** The scopes the TV device client requests, as the box's build sends them in `scope`. */
    public const string TV_DEVICE_SCOPES = 'profile library playlist preferences live';

    public function __construct(
        private readonly ClientRepositoryInterface $clientRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('origin', null, InputOption::VALUE_REQUIRED, 'Origin for a newly created first-party client', 'https://baander.test');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $origin = $input->getOption('origin');
        $parsed = parse_url($origin);
        if ($parsed === false || !isset($parsed['host'], $parsed['scheme'])
            || !in_array($parsed['scheme'], ['http', 'https'], true)
            || (isset($parsed['user']) || isset($parsed['pass'])) || isset($parsed['query']) || isset($parsed['fragment'])
            || (isset($parsed['path']) && $parsed['path'] !== '' && $parsed['path'] !== '/')
        ) {
            $io->error('Provide an HTTP or HTTPS origin without credentials, path, query or fragment.');

            return Command::INVALID;
        }
        $origin = rtrim($origin, '/');
        $spa = $this->seedClient(
            'Bånder SPA',
            PublicId::fromString(self::SPA_PUBLIC_ID),
            $io,
            static fn (string $name, PublicId $publicId): Client => Client::create(
                name: $name,
                redirectUris: [$origin],
                firstParty: true,
                passwordClient: true,
                publicId: $publicId,
            ),
        );
        $tv = $this->seedClient(
            'Bånder TV',
            PublicId::fromString(self::TV_DEVICE_PUBLIC_ID),
            $io,
            static fn (string $name, PublicId $publicId): Client => Client::create(
                name: $name,
                redirectUris: [],
                deviceClient: true,
                publicId: $publicId,
            ),
        );

        $io->success('The OAuth clients are ready.');
        $io->table(
            ['App', 'Public ID', 'Name'],
            TerminalText::literalRows([
                ['SPA', $spa->getPublicId()->toString(), $spa->getName()],
                ['TV', $tv->getPublicId()->toString(), $tv->getName()],
            ]),
        );
        $io->text('The TV device client requests the scopes: ' . self::TV_DEVICE_SCOPES);

        $io->section('This ID is already set in .env for the dev environment:');
        $io->text('AUTH_SPA_CLIENT_ID=' . $spa->getPublicId()->toString());

        return Command::SUCCESS;
    }

    /**
     * Find-or-create a client by its fixed public ID, so the command is
     * idempotent and safe to run repeatedly (including after a DB reset).
     *
     * @param \Closure(string, PublicId): Client $create
     */
    private function seedClient(string $name, PublicId $publicId, SymfonyStyle $io, \Closure $create): Client
    {
        $existing = $this->clientRepository->findClientByPublicId($publicId);

        if ($existing !== null) {
            $io->text(sprintf('<comment>•</comment> Client exists: %s (%s)', TerminalText::literal($name), $publicId->toString()));

            return $existing;
        }

        $client = $create($name, $publicId);
        $this->clientRepository->saveClient($client);

        $io->text(sprintf('<info>✓</info> Created client: %s (%s)', TerminalText::literal($name), $publicId->toString()));

        return $client;
    }
}
