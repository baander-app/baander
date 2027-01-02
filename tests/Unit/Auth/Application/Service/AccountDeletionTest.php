<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Application\Service;

use App\Auth\Application\Service\AccountDeletion;
use App\Auth\Application\Service\ChainConnectionCloser;
use App\Auth\Application\Service\CredentialChangeRevoker;
use App\Auth\Application\Service\DepartureFollowUps;
use App\Auth\Application\Service\SuperAdminContinuity;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\AppKeyRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\RefreshTokenRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\AccountDeletionPartInterface;
use App\Shared\Application\Port\AccountDepartureFollowUpInterface;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\DeletionInParts;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\AccountDeletions;
use App\Tests\Fixtures\Shared\Deletions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class AccountDeletionTest extends TestCase
{
    private User $member;
    private MockClock $clock;
    private bool $isOpen = false;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->member = User::register(new Email('ghita@baander.app'), 'hash', 'Ghita Nørby');
        $this->clock = new MockClock('2027-01-02 20:00:00');
    }

    /** The member has left their party, whose transcode would keep a slot until the end otherwise. */
    public function testTheFollowUpsOfTheDepartureRunRightAfterTheFirstTransaction(): void
    {
        $this->deletion()->begin($this->member);

        self::assertSame(['mark', 'depart: DeletionBegan', 'revoke', 'commit', 'follow up'], $this->log);
    }

    /** Whoever deletes the account again goes on with the deletion. What ended the first time does not end twice. */
    public function testAMarkedAccountOnlyGetsASignOfLife(): void
    {
        $this->member = AccountDeletions::begun($this->member);

        $this->deletion()->begin($this->member);

        self::assertSame(['sign of life', 'commit', 'follow up'], $this->log);
    }

    public function testALongDeletionGivesASignOfLifeEveryTwentySeconds(): void
    {
        $parts = 0;
        $part = $this->createStub(AccountDeletionPartInterface::class);
        $part->method('lockSome')->willReturnCallback(function () use (&$parts): ?\Closure {
            return ++$parts > 6 ? null : function (): void {
                $this->clock->sleep(9);
                $this->log[] = 'part';
            };
        });

        $this->deletion([$part])->finish($this->member->getId());

        self::assertSame(
            ['part', 'part', 'part', 'sign of life', 'part', 'part', 'part', 'sign of life'],
            array_diff($this->log, ['commit', 'depart: AccountDeleted', 'delete']) |> array_values(...),
        );
        self::assertSame('commit', $this->log[array_search('sign of life', $this->log, true) + 1], 'It has a transaction of its own, which runs again when the row is held.');
    }

    /** @param list<AccountDeletionPartInterface> $parts */
    private function deletion(array $parts = []): AccountDeletion
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('lockAndFind')->willReturnCallback(fn (): User => $this->member);
        $users->method('lockCredentialEpoch')->willReturn(1);
        foreach (['beginDeletion' => 'mark', 'keepDeletion' => 'sign of life', 'delete' => 'delete'] as $method => $step) {
            $users->method($method)->willReturnCallback(function () use ($step): void {
                self::assertTrue($this->isOpen, $step);
                $this->log[] = $step;
            });
        }
        $accessTokens = $this->createStub(AccessTokenRepositoryInterface::class);
        $accessTokens->method('revokeForUser')->willReturnCallback(function (): array {
            $this->log[] = 'revoke';

            return [];
        });
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            $this->isOpen = true;
            $result = $operation();
            $this->isOpen = false;
            $this->log[] = 'commit';

            return $result;
        });
        $participant = $this->createStub(AccountDepartureParticipantInterface::class);
        $participant->method('depart')->willReturnCallback(function (Uuid $user, AccountDepartureReason $reason): void {
            $this->log[] = 'depart: ' . $reason->name;
        });
        $followUp = $this->createStub(AccountDepartureFollowUpInterface::class);
        $followUp->method('departed')->willReturnCallback(function (): void {
            self::assertFalse($this->isOpen);
            $this->log[] = 'follow up';
        });

        return new AccountDeletion(
            $users,
            new CredentialChangeRevoker($users, $accessTokens, $this->createStub(RefreshTokenRepositoryInterface::class), $this->createStub(AppKeyRepositoryInterface::class), new ChainConnectionCloser($this->createStub(LiveConnectionsPortInterface::class), new NullLogger())),
            new SuperAdminContinuity($users),
            Deletions::withoutLock($transaction),
            new DeletionInParts($this->createStub(SleeperInterface::class), $this->clock),
            $this->clock,
            [$participant],
            $parts,
            new DepartureFollowUps([$followUp], new NullLogger()),
        );
    }
}
