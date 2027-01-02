<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\FinishAccountDeletionsCommand;
use App\Auth\Application\Service\AccountDeletion;
use App\Auth\Application\Service\DepartureFollowUps;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\ServiceUnavailableException;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Finishes the deletions of accounts that broke off: those that began and show no sign of life any more, the one that
 * was left alone for the longest time first.
 *
 * Taking one up is its sign of life. So no other run takes the same one, a deletion that fails comes up again in two
 * minutes, behind the others, and a request that still works is left alone.
 *
 * A deletion that fails is logged with its reason, and the run goes on with the next. A run with any failure throws
 * ServiceUnavailableException at its end, so the scheduler and the console record it as failed.
 */
final readonly class FinishAccountDeletionsHandler
{
    /** The others wait for the next run. */
    private const int AT_ONCE = 100;

    public function __construct(
        private UserRepositoryInterface $users,
        private AccountDeletion $deletion,
        private DepartureFollowUps $followUps,
        private JobCancellationCheckpointInterface $cancellation,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int how many accounts are gone
     *
     * @throws JobCancelledException       when an operator cancelled the run; the account at hand is finished by then
     * @throws ServiceUnavailableException when one or more deletions failed; its details count the finished ones and list the public IDs of the others
     */
    #[AsMessageHandler]
    public function __invoke(FinishAccountDeletionsCommand $command): int
    {
        $finished = 0;
        $failures = [];
        while ($finished + count($failures) < self::AT_ONCE) {
            $this->cancellation->check();
            $user = $this->users->takeUpDeletion(AccountDeletion::IDLE_SECONDS);
            if ($user === null) {
                break;
            }
            $this->followUps->run($user);
            try {
                $this->deletion->finish($user->getId());
                ++$finished;
            } catch (Throwable $failure) {
                $account = $user->getPublicId()->toString();
                $this->logger->error(
                    'The deletion of the account "{user}", which cannot sign in any more, failed again and is tried once more in two minutes: {reason}',
                    ['user' => $account, 'reason' => $failure->getMessage(), 'exception' => $failure],
                );
                $failures[$account] = $failure;
            }
        }
        if ($failures !== []) {
            $failed = array_keys($failures);

            throw new ServiceUnavailableException(
                sprintf('Finished the deletion of %d account(s); %d failed: %s. The log names each failure.', $finished, count($failed), implode(', ', $failed)),
                ['finished' => $finished, 'failed' => $failed],
                array_first($failures),
            );
        }

        return $finished;
    }
}
