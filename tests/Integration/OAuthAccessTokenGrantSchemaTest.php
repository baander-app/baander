<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every stored access token names the grant that began its chain: the schema takes each grant of
 * SignInGrant, refuses any other value and supplies no default for a token without one.
 */
final class OAuthAccessTokenGrantSchemaTest extends TestCase
{
    use OwnershipPersistenceHarness;

    private const array TIMES = ['created_at' => '2026-11-22 12:00:00+00', 'updated_at' => '2026-11-22 12:00:00+00'];

    public function testEverySignInGrantIsStored(): void
    {
        $grants = array_column(SignInGrant::cases(), 'value');
        self::assertSame(['password', 'passkey', 'authorization_code', 'device_code'], $grants);
        [$client, $user] = [$this->insertClient(), $this->createUser()];

        foreach ($grants as $grant) {
            $token = $this->insertAccessToken($client, $user, ['grant_type' => $grant]);
            self::assertSame($grant, $this->manager->getConnection()->fetchOne('SELECT grant_type FROM oauth_access_tokens WHERE id = ?', [$token->toString()]));
        }
    }

    /** @param array{grant_type?: string} $grant */
    #[DataProvider('tokensWithoutAKnownGrant')]
    public function testATokenWithoutAKnownGrantIsRefused(array $grant, string $state, string $violated): void
    {
        [$client, $user] = [$this->insertClient(), $this->createUser()];
        $connection = $this->manager->getConnection();

        $connection->beginTransaction();
        try {
            $this->insertAccessToken($client, $user, $grant);
            self::fail('The token satisfied ' . $violated . '.');
        } catch (DriverException $error) {
            self::assertSame($state, $error->getSQLState());
            self::assertStringContainsString($violated, $error->getMessage());
        } finally {
            $connection->rollBack();
        }
    }

    /** @return iterable<string, array{array{grant_type?: string}, string, string}> the grant column, the SQLSTATE and what the token violates */
    public static function tokensWithoutAKnownGrant(): iterable
    {
        yield 'unknown grant' => [['grant_type' => 'client_credentials'], '23514', 'chk_oauth_access_tokens_grant_type'];
        yield 'no grant' => [[], '23502', 'column "grant_type" of relation "oauth_access_tokens"'];
    }

    private function insertClient(): Uuid
    {
        $id = Uuid::generate();
        $this->manager->getConnection()->insert('oauth_clients', [
            'id' => $id->toString(),
            'public_id' => new PublicId()->toString(),
            'name' => 'Grant player',
            'redirect' => '["https://player.baander.app/callback"]',
            ...self::TIMES,
        ]);

        return $id;
    }

    /** @param array{grant_type?: string} $grant */
    private function insertAccessToken(Uuid $client, Uuid $user, array $grant): Uuid
    {
        $id = Uuid::generate();
        $this->manager->getConnection()->insert('oauth_access_tokens', [
            'id' => $id->toString(),
            'token_id' => random_bytes(40) |> bin2hex(...),
            'client_id' => $client->toString(),
            'user_id' => $user->toString(),
            'credential_epoch' => 0,
            ...self::TIMES,
            ...$grant,
        ]);

        return $id;
    }
}
