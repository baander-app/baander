<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\FinishAccountDeletionsCommand;
use App\Auth\Application\CommandHandler\User\FinishAccountDeletionsHandler;
use App\Auth\Application\Service\AccountDeletion;
use App\Auth\Application\Service\CredentialChangeRevoker;
use App\Auth\Application\Service\SuperAdminContinuity;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\ServiceUnavailableException;
use App\Shared\Application\Port\AccountDeletionPartInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Tests\Fixtures\Shared\Deletions;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Clock\NativeClock;

final class FinishAccountDeletionsHandlerTest extends TestCase
{
    public function testAnAccountThatFailsIsLoggedWithItsReasonAndHoldsUpNoOther(): void
    {
        $failing = User::register(new Email('ghita@baander.app'), 'hash', 'Ghita Nørby');
        $next = User::register(new Email('ove@baander.app'), 'hash', 'Ove Sprogøe');
        $waiting = [$failing, $next];
        $deleted = [];
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('takeUpDeletion')->willReturnCallback(static function (int $idle) use (&$waiting): ?User {
            self::assertSame(AccountDeletion::IDLE_SECONDS, $idle);

            return array_shift($waiting);
        });
        $users->method('lockCredentialEpoch')->willReturn(1);
        $users->method('delete')->willReturnCallback(static function (Uuid $id) use (&$deleted): void {
            $deleted[] = $id;
        });
        $part = $this->createStub(AccountDeletionPartInterface::class);
        $part->method('lockSome')->willReturnCallback(static fn (Uuid $user): ?\Closure => $user->equals($failing->getId()) ? throw new RuntimeException('The disk is full.') : null);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::anything(),
            self::callback(static fn (array $context): bool => $context['user'] === $failing->getPublicId()->toString() && $context['reason'] === 'The disk is full.'),
        );
        $deletion = new AccountDeletion(
            $users,
            new ReflectionClass(CredentialChangeRevoker::class)->newInstanceWithoutConstructor(),
            new SuperAdminContinuity($users),
            Deletions::withoutLock(new PassThroughTransaction()),
            Deletions::inParts(),
            new NativeClock(),
            [],
            [$part],
        );

        try {
            new FinishAccountDeletionsHandler($users, $deletion, $logger)(new FinishAccountDeletionsCommand());
            self::fail('The run has a failure.');
        } catch (ServiceUnavailableException $failure) {
            self::assertSame(['finished' => 1, 'failed' => [$failing->getPublicId()->toString()]], $failure->details);
        }

        self::assertSame([$next->getId()], $deleted);
    }
}
