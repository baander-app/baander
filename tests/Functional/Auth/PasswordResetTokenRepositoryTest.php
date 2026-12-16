<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;

final class PasswordResetTokenRepositoryTest extends TestCase
{
    public function testItsOwnerRedeemsATokenOnceAndOnlyAHashIsStored(): void
    {
        $user = $this->createTestUser();
        $other = $this->createTestUser();
        $this->tokens()->issue($user->getId(), 'raw-token-a', new \DateTimeImmutable('+1 hour'));

        $stored = $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM password_reset_tokens');
        $this->assertIsArray($stored);
        $this->assertSame(hash('sha256', 'raw-token-a'), $stored['token_hash']);
        $this->assertNotContains('raw-token-a', $stored);

        $this->assertTrue($user->getId()->equals($this->tokens()->ownerOf('raw-token-a')));
        $this->assertFalse($this->tokens()->redeem('raw-token-a', $other->getId(), new \DateTimeImmutable()), 'Only the owner redeems the token.');
        $this->assertSame(1, $this->outstanding(), 'Another user\'s attempt leaves the token in place.');
        $this->assertTrue($this->tokens()->redeem('raw-token-a', $user->getId(), new \DateTimeImmutable()));
        $this->assertFalse($this->tokens()->redeem('raw-token-a', $user->getId(), new \DateTimeImmutable()), 'A token is single use.');
        $this->assertNull($this->tokens()->ownerOf('raw-token-a'));
        $this->assertNull($this->tokens()->ownerOf('unknown-token'));
        $this->assertFalse($this->tokens()->redeem('unknown-token', $user->getId(), new \DateTimeImmutable()));
    }

    public function testATokenExpiresAtItsExactExpiryInstantInAnySessionZone(): void
    {
        $user = $this->createTestUser();
        $connection = $this->entityManager->getConnection();
        // Transaction-scoped: the test transaction rolls it back with the rows.
        $connection->executeStatement("SET LOCAL TIME ZONE 'America/St_Johns'");
        $this->assertSame('America/St_Johns', $connection->fetchOne('SHOW TIME ZONE'));
        // 2030-01-02 03:04:05.500000 UTC, given in a zone whose offset is not a whole hour.
        $expiresAt = new \DateTimeImmutable('2030-01-02 08:49:05.500000', new \DateTimeZone('Asia/Kathmandu'));

        $this->tokens()->issue($user->getId(), 'raw-token-b', $expiresAt);
        $this->assertSame('2030-01-02 03:04:05.500000', $connection->fetchOne(
            "SELECT to_char(expires_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM password_reset_tokens",
        ));
        $this->assertFalse($this->tokens()->redeem('raw-token-b', $user->getId(), $expiresAt), 'The expiry instant is already too late.');
        $this->assertSame(0, $this->outstanding(), 'An expired token is removed when presented.');

        $this->tokens()->issue($user->getId(), 'raw-token-b', $expiresAt);
        $this->assertTrue(
            $this->tokens()->redeem('raw-token-b', $user->getId(), $expiresAt->modify('-1 microsecond')),
            'A microsecond before expiry, in the same second, the token is still valid.',
        );
    }

    public function testIssuingReplacesTheUsersEarlierToken(): void
    {
        $user = $this->createTestUser();
        $this->tokens()->issue($user->getId(), 'first-token', new \DateTimeImmutable('+1 hour'));
        $this->tokens()->issue($user->getId(), 'second-token', new \DateTimeImmutable('+1 hour'));

        $this->assertSame(1, $this->outstanding());
        $this->assertFalse($this->tokens()->redeem('first-token', $user->getId(), new \DateTimeImmutable()));
        $this->assertTrue($this->tokens()->redeem('second-token', $user->getId(), new \DateTimeImmutable()));
    }

    public function testRevokingRemovesOnlyThatUsersToken(): void
    {
        $owner = $this->createTestUser();
        $other = $this->createTestUser();
        $this->tokens()->issue($owner->getId(), 'owner-token', new \DateTimeImmutable('+1 hour'));
        $this->tokens()->issue($other->getId(), 'other-token', new \DateTimeImmutable('+1 hour'));

        $this->tokens()->revokeForUser($owner->getId());
        $this->tokens()->revokeForUser(Uuid::generate());

        $this->assertFalse($this->tokens()->redeem('owner-token', $owner->getId(), new \DateTimeImmutable()));
        $this->assertTrue($this->tokens()->redeem('other-token', $other->getId(), new \DateTimeImmutable()));
    }

    public function testATokenCannotRedeemForALaterAccountWithTheSameEmail(): void
    {
        $email = 'recycled-' . bin2hex(random_bytes(4)) . '@baander.app';
        $first = $this->createTestUser($email);
        $this->tokens()->issue($first->getId(), 'recycled-token', new \DateTimeImmutable('+1 hour'));
        $this->userRepository->delete($first->getId());

        $second = $this->createTestUser($email);

        $this->assertNull($this->tokens()->ownerOf('recycled-token'));
        $this->assertFalse($this->tokens()->redeem('recycled-token', $second->getId(), new \DateTimeImmutable()));
    }

    private function outstanding(): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT count(*) FROM password_reset_tokens');
    }

    private function tokens(): PasswordResetTokenRepositoryInterface
    {
        $repository = static::getContainer()->get(PasswordResetTokenRepositoryInterface::class);
        $this->assertInstanceOf(PasswordResetTokenRepositoryInterface::class, $repository);

        return $repository;
    }
}
