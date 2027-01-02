<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Auth;

use App\Auth\Application\CommandHandler\User\DeleteUserHandler;
use App\Auth\Application\Service\AccountDeletion;
use App\Auth\Application\Service\ChainConnectionCloser;
use App\Auth\Application\Service\CredentialChangeRevoker;
use App\Auth\Application\Service\DepartureFollowUps;
use App\Auth\Application\Service\SuperAdminContinuity;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Model\UserState;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Auth\Infrastructure\Doctrine\Repository\AppKeyRepository;
use App\Auth\Infrastructure\Repository\OAuth\AccessTokenRepository;
use App\Auth\Infrastructure\Repository\OAuth\RefreshTokenRepository;
use App\Shared\Application\Port\AccountDeletionPartInterface;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\DeletionTransaction;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Shared\Deletions;
use Doctrine\ORM\EntityManager;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/** The production deletion of an account for a test that puts it together itself, without a web server. */
final class AccountDeletions
{
    /**
     * For a race over a disposable schema.
     *
     * @param list<AccountDepartureParticipantInterface> $participants
     * @param list<AccountDeletionPartInterface>         $parts
     */
    public static function over(EntityManager $manager, TransactionPortInterface $transaction, array $participants = [], array $parts = []): DeleteUserHandler
    {
        return self::handler(
            SuperAdminRemovalRace::users($manager),
            self::credentials($manager),
            Deletions::in($transaction, $manager->getConnection()),
            $participants,
            $parts,
        );
    }

    /**
     * @param list<AccountDepartureParticipantInterface> $participants
     * @param list<AccountDeletionPartInterface>         $parts
     */
    public static function handler(
        UserRepositoryInterface $users,
        CredentialChangeRevoker $credentials,
        DeletionTransaction $deletions,
        array $participants = [],
        array $parts = [],
        ?LiveConnectionsPortInterface $liveConnections = null,
        LoggerInterface $logger = new NullLogger(),
        DepartureFollowUps $followUps = new DepartureFollowUps([], new NullLogger()),
    ): DeleteUserHandler {
        return new DeleteUserHandler(
            new UserLookup($users),
            new AccountDeletion($users, $credentials, new SuperAdminContinuity($users), $deletions, Deletions::inParts(), new NativeClock(), $participants, $parts, $followUps),
            $liveConnections ?? self::noLiveConnections(),
            $logger,
        );
    }

    /** The account as it is from the first transaction of its deletion on. */
    public static function begun(User $user): User
    {
        return User::reconstitute(new UserState(...[...get_object_vars($user->getState()), 'disabled' => true, 'beingDeleted' => true]));
    }

    public static function credentials(EntityManager $manager): CredentialChangeRevoker
    {
        return new CredentialChangeRevoker(
            SuperAdminRemovalRace::users($manager),
            new AccessTokenRepository($manager, new JsonEncoder()),
            new RefreshTokenRepository($manager, new JsonEncoder()),
            new AppKeyRepository($manager),
            new ChainConnectionCloser(self::noLiveConnections(), new NullLogger()),
        );
    }

    public static function noLiveConnections(): LiveConnectionsPortInterface
    {
        return new class () implements LiveConnectionsPortInterface {
            public function closeForUser(Uuid $userId): int
            {
                return 0;
            }

            public function closeForAccessTokens(array $accessTokenIds): int
            {
                return 0;
            }
        };
    }
}
