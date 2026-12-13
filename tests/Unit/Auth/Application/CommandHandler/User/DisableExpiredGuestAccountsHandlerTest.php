<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\DisableExpiredGuestAccountsCommand;
use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Application\CommandHandler\User\DisableExpiredGuestAccountsHandler;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\ServiceUnavailableException;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

/**
 * The expiry sweep disables each expired guest on its own, so a guest whose disable fails does
 * not keep the later guests enabled, and a run with a failure still ends as failed.
 */
final class DisableExpiredGuestAccountsHandlerTest extends TestCase
{
    /** @var list<string> the guest public IDs the sweep dispatched a disable for, in order */
    private array $dispatched = [];

    public function testDisablesEveryExpiredGuestAndCountsThem(): void
    {
        $first = new PublicId();
        $second = new PublicId();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $handler = $this->handler([$first, $second], [], $logger);
        $disabled = $handler(new DisableExpiredGuestAccountsCommand());

        self::assertSame(2, $disabled);
        self::assertSame([$first->toString(), $second->toString()], $this->dispatched);
    }

    public function testCarriesOnPastAFailingGuestAndThenFailsTheRun(): void
    {
        $failing = new PublicId();
        $next = new PublicId();
        $cause = new RuntimeException('Lock wait timeout.');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(
                self::anything(),
                self::callback(
                    static fn (array $context): bool => $context['guest'] === $failing->toString()
                        && $context['exception'] === $cause,
                ),
            );

        $handler = $this->handler([$failing, $next], [$failing->toString() => $cause], $logger);
        try {
            $handler(new DisableExpiredGuestAccountsCommand());
            self::fail('A run with a failed guest must fail.');
        } catch (ServiceUnavailableException $failure) {
            self::assertSame(['disabled' => 1, 'failed' => [$failing->toString()]], $failure->details);
            self::assertSame($cause, $failure->getPrevious());
            self::assertStringContainsString($failing->toString(), $failure->getMessage());
        }

        self::assertSame([$failing->toString(), $next->toString()], $this->dispatched);
    }

    /**
     * @param list<PublicId>            $expired the guests the expiry query returns, longest expired first
     * @param array<string, Throwable>  $failing the failure each named guest's disable throws
     */
    private function handler(array $expired, array $failing, LoggerInterface $logger): DisableExpiredGuestAccountsHandler
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findExpiredGuestPublicIds')->willReturn($expired);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message) use ($failing): Envelope {
            self::assertInstanceOf(DisableUserCommand::class, $message);
            self::assertNotNull($message->getOnlyIfGuestExpiredAt());
            $guestId = $message->getIdentifier();
            $this->dispatched[] = $guestId;
            if (isset($failing[$guestId])) {
                throw new HandlerFailedException(new Envelope($message), [$failing[$guestId]]);
            }

            $guest = User::createGuest('Guest', new DateTimeImmutable('-1 minute'));
            $guest->disable();

            return new Envelope($message, [new HandledStamp($guest, 'handler')]);
        });

        return new DisableExpiredGuestAccountsHandler($users, $bus, $logger);
    }
}
