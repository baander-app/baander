<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\AppKey;

use App\Auth\Application\Command\AppKey\CreateAppKeyCommand;
use App\Auth\Application\DTO\CreatedAppKey;
use App\Auth\Application\Exception\AppKeyLimitReachedException;
use App\Auth\Application\Exception\CredentialsChangedException;
use App\Auth\Application\Exception\EmailUnverifiedException;
use App\Auth\Application\Exception\StepUpFailedException;
use App\Auth\Application\Exception\StepUpRateLimitedException;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Port\SubsonicCredentialCipherInterface;
use App\Auth\Application\Service\StepUpVerifier;
use App\Auth\Domain\Model\AppKey;
use App\Auth\Domain\Model\AppKeySecret;
use App\Auth\Domain\Repository\AppKeyRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Makes an app key after step-up.
 *
 * The user row's lock orders the insert against a credential change, which deletes every key of the
 * account: a key whose step-up came before the change carries the older epoch and is refused. The same
 * lock makes concurrent creations count in turn.
 */
final readonly class CreateAppKeyHandler
{
    public const int KEYS_PER_USER = 20;

    public function __construct(
        private UserRepositoryInterface $users,
        private AppKeyRepositoryInterface $keys,
        private StepUpVerifier $stepUp,
        private SubsonicCredentialCipherInterface $cipher,
        private TransactionPortInterface $transaction,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws EmailUnverifiedException    when the member's address is not verified, before any step-up attempt is spent
     * @throws StepUpFailedException       when the step-up proof does not confirm the member
     * @throws StepUpRateLimitedException  when the account has used up its step-up attempts
     * @throws AppKeyLimitReachedException when the member already holds KEYS_PER_USER keys
     * @throws CredentialsChangedException when the account's credentials changed after the member was read
     */
    #[AsMessageHandler]
    public function __invoke(CreateAppKeyCommand $command): CreatedAppKey
    {
        $user = $this->users->findByUuid($command->userId)
            ?? throw UserNotFoundException::forIdentifier($command->userId->toString());
        EmailUnverifiedException::unlessVerified($user);
        $this->stepUp->verify($user, $command->stepUp);

        $secret = AppKeySecret::generate();
        $key = AppKey::create(
            $user->getId(),
            $command->name,
            $secret->hash(),
            $secret->toString() |> $this->cipher->seal(...),
            $this->clock->now(),
        );
        $this->transaction->run(function () use ($user, $key): void {
            if ($this->users->lockCredentialEpoch($key->userId) !== $user->getCredentialEpoch()) {
                throw new CredentialsChangedException();
            }
            if ($this->keys->countForUser($key->userId) >= self::KEYS_PER_USER) {
                throw new AppKeyLimitReachedException(self::KEYS_PER_USER);
            }
            $this->keys->add($key);
        });

        return new CreatedAppKey($key, $secret);
    }
}
