<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Domain\Model\Passkey\Passkey;
use App\Auth\Domain\Repository\Passkey\PasskeyRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;

final class PasskeyRepositoryTest extends TestCase
{
    /**
     * A sign-in and a step-up read the same stored counter and verify the same passkey at once;
     * whichever records its use last must not store the lower counter over the higher one.
     */
    public function testARecordedUseNeverMovesTheSignatureCounterBack(): void
    {
        $user = $this->createTestUser();
        $stored = Passkey::create(Uuid::generate(), 'Laptop', 'credential-' . bin2hex(random_bytes(8)), [], 7);
        $this->passkeys()->save($stored, $user->getId());
        $signIn = $this->reloaded($stored);
        $stepUp = $this->reloaded($stored);
        $signIn->updateCounter(9);
        $stepUp->updateCounter(8);

        $this->passkeys()->markUsed($signIn);
        $this->passkeys()->markUsed($stepUp);

        $recorded = $this->reloaded($stored);
        self::assertSame(9, $recorded->getCounter());
        self::assertNotNull($recorded->getLastUsedAt());
    }

    public function testARecordedUseStoresAHigherCounter(): void
    {
        $user = $this->createTestUser();
        $stored = Passkey::create(Uuid::generate(), 'Laptop', 'credential-' . bin2hex(random_bytes(8)), [], 7);
        $this->passkeys()->save($stored, $user->getId());
        $used = $this->reloaded($stored);
        $used->updateCounter(12);

        $this->passkeys()->markUsed($used);

        self::assertSame(12, $this->reloaded($stored)->getCounter());
    }

    private function reloaded(Passkey $passkey): Passkey
    {
        $this->entityManager->clear();
        $reloaded = $this->passkeys()->ofId($passkey->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function passkeys(): PasskeyRepositoryInterface
    {
        $passkeys = static::getContainer()->get(PasskeyRepositoryInterface::class);
        self::assertInstanceOf(PasskeyRepositoryInterface::class, $passkeys);

        return $passkeys;
    }
}
