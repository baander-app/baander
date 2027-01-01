<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification\Application\Handler;

use App\Auth\Domain\Event\EmailVerified;
use App\Auth\Domain\Event\OAuth\TokenRevoked;
use App\Auth\Domain\Event\Passkey\PasskeyRegistered;
use App\Auth\Domain\Event\PasswordChanged;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Model\UserState;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Library\Application\Query\LibraryMembershipQueryPort;
use App\Library\Domain\Event\LibraryScanCompleted;
use App\Notification\Application\DTO\CreateNotificationCommand;
use App\Notification\Application\DTO\SendEmailCommand;
use App\Notification\Application\DTO\SendPushCommand;
use App\Notification\Application\DTO\TranslatableParameter;
use App\Notification\Application\Handler\CreateNotificationHandler;
use App\Notification\Application\Service\NotificationContentResolver;
use App\Notification\Domain\Model\Notification;
use App\Notification\Domain\Repository\NotificationPreferenceRepositoryInterface;
use App\Notification\Domain\Repository\NotificationRepositoryInterface;
use App\Notification\Domain\Service\EventCategoryResolver;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Party\Domain\Event\PartyInvitationIssued;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CreateNotificationHandlerTest extends TestCase
{
    private EventCategoryResolver $categoryResolver;
    private NotificationContentResolver $contentResolver;
    private TranslatorInterface $translator;
    private NotificationRepositoryInterface&Stub $notificationRepository;
    private NotificationPreferenceRepositoryInterface&Stub $preferenceRepository;
    private LibraryMembershipQueryPort&Stub $libraryMembershipQuery;
    private UserRepositoryInterface&Stub $userRepository;
    private MessageBusInterface&Stub $bus;

    protected function setUp(): void
    {
        $this->categoryResolver = new EventCategoryResolver();
        $this->contentResolver = new NotificationContentResolver();
        $translator = $this->createStub(TranslatorInterface::class);
        $this->notificationRepository = $this->createStub(NotificationRepositoryInterface::class);
        $this->preferenceRepository = $this->createStub(NotificationPreferenceRepositoryInterface::class);
        $this->preferenceRepository->method('isEnabled')->willReturn(true);
        $this->libraryMembershipQuery = $this->createStub(LibraryMembershipQueryPort::class);
        $this->userRepository = $this->createStub(UserRepositoryInterface::class);
        $this->userRepository->method('findByUuid')->willReturnCallback(fn (Uuid $id): User => $this->user($id, isVerified: false));
        $this->bus = $this->createStub(MessageBusInterface::class);

        $translator->method('trans')->willReturnCallback(
            fn (string $id, array $params = [], ?string $domain = null, ?string $locale = null) => $id,
        );
        $this->translator = $translator;
    }

    private function createHandler(): CreateNotificationHandler
    {
        return new CreateNotificationHandler(
            $this->categoryResolver,
            $this->contentResolver,
            $this->translator,
            $this->notificationRepository,
            $this->preferenceRepository,
            $this->libraryMembershipQuery,
            $this->userRepository,
            $this->bus,
        );
    }

    public function testPasswordChangedCreatesNotificationForUser(): void
    {
        $this->notificationRepository = $this->createMock(NotificationRepositoryInterface::class);

        $userId = Uuid::generate();
        $command = new CreateNotificationCommand(
            eventClass: PasswordChanged::class,
            payload: ['user_id' => $userId->toString(), 'email' => 'test@baander.app', 'occurred_at' => '2026-04-19T00:00:00+00:00'],
            eventName: 'user.password_changed',
        );

        $this->notificationRepository->expects($this->once())->method('save');
        $this->bus->method('dispatch')->willReturnCallback(fn (object $m) => new Envelope($m));

        $this->createHandler()($command);
    }

    public function testLibraryScanCreatesNotificationsForAllLibraryUsers(): void
    {
        $this->notificationRepository = $this->createMock(NotificationRepositoryInterface::class);

        $libraryId = Uuid::generate();
        $user1 = Uuid::generate();
        $user2 = Uuid::generate();

        $this->libraryMembershipQuery->method('findUserIdsForLibrary')
            ->willReturn([$user1->toString(), $user2->toString()]);

        $command = new CreateNotificationCommand(
            eventClass: LibraryScanCompleted::class,
            payload: ['library_id' => $libraryId->toString(), 'files_discovered' => 150, 'files_processed' => 120, 'occurred_at' => '2026-04-19T00:00:00+00:00'],
            eventName: 'library.scan_completed',
        );

        $this->notificationRepository->expects($this->exactly(2))->method('save');
        $this->bus->method('dispatch')->willReturnCallback(fn (object $m) => new Envelope($m));

        $this->createHandler()($command);
    }

    public function testUnmappedEventProducesNoNotification(): void
    {
        $this->notificationRepository = $this->createMock(NotificationRepositoryInterface::class);

        $command = new CreateNotificationCommand(
            eventClass: EmailVerified::class,
            payload: ['user_id' => Uuid::generate()->toString(), 'email' => 'listener@baander.app', 'occurred_at' => '2026-10-07T00:00:00+00:00'],
            eventName: 'user.email_verified',
        );

        $this->notificationRepository->expects($this->never())->method('save');

        $this->createHandler()($command);
    }

    public function testLibraryWithNoUsersCreatesNoNotification(): void
    {
        $this->notificationRepository = $this->createMock(NotificationRepositoryInterface::class);

        $libraryId = Uuid::generate();

        $this->libraryMembershipQuery->method('findUserIdsForLibrary')
            ->willReturn([]);

        $command = new CreateNotificationCommand(
            eventClass: LibraryScanCompleted::class,
            payload: ['library_id' => $libraryId->toString(), 'files_discovered' => 10, 'files_processed' => 5, 'occurred_at' => '2026-04-19T00:00:00+00:00'],
            eventName: 'library.scan_completed',
        );

        $this->notificationRepository->expects($this->never())->method('save');

        $this->createHandler()($command);
    }

    public function testEventWithoutUserIdAndNotLibraryScopedCreatesNoNotification(): void
    {
        $this->notificationRepository = $this->createMock(NotificationRepositoryInterface::class);

        $command = new CreateNotificationCommand(
            eventClass: TokenRevoked::class,
            payload: ['token_id' => 'abc', 'token_type' => 'access_token'],
            eventName: 'token.revoked',
        );

        $this->notificationRepository->expects($this->never())->method('save');

        $this->createHandler()($command);
    }

    public function testLibraryScanStoresParametersWithFileCounts(): void
    {
        $this->notificationRepository = $this->createMock(NotificationRepositoryInterface::class);

        $userId = Uuid::generate();
        $libraryId = Uuid::generate();

        $this->libraryMembershipQuery->method('findUserIdsForLibrary')
            ->willReturn([$userId->toString()]);

        $command = new CreateNotificationCommand(
            eventClass: LibraryScanCompleted::class,
            payload: ['library_id' => $libraryId->toString(), 'files_discovered' => 200, 'files_processed' => 180, 'occurred_at' => '2026-04-19T00:00:00+00:00'],
            eventName: 'library.scan_completed',
        );

        $this->notificationRepository->expects($this->once())->method('save')
            ->with($this->callback(function (Notification $notification) {
                $params = $notification->getParameters();
                return $params !== null
                    && ($params['body']['filesDiscovered'] ?? null) === 200
                    && ($params['body']['filesProcessed'] ?? null) === 180;
            }));
        $this->bus->method('dispatch')->willReturnCallback(fn (object $m) => new Envelope($m));

        $this->createHandler()($command);
    }

    public function testEmailCommandDispatchedForVerifiedUser(): void
    {
        $this->userRepository = $this->createMock(UserRepositoryInterface::class);
        $this->bus = $this->createMock(MessageBusInterface::class);

        $userId = Uuid::generate();

        $user = User::reconstitute(new UserState(
            id: $userId,
            publicId: new PublicId(),
            name: 'Test',
            email: 'user@baander.app',
            password: 'hashed',
            totpSecretCiphertext: null,
            createdAt: new \DateTimeImmutable(),
            updatedAt: new \DateTimeImmutable(),
            emailVerifiedAt: new \DateTimeImmutable('-1 day'),
        ));

        $this->userRepository->expects($this->once())->method('findByUuid')->with($userId)->willReturn($user);

        $command = new CreateNotificationCommand(
            eventClass: PasswordChanged::class,
            payload: ['user_id' => $userId->toString(), 'email' => 'user@baander.app', 'occurred_at' => '2026-04-19T00:00:00+00:00'],
            eventName: 'user.password_changed',
        );

        // Expects email + push + webhook dispatches (3 total)
        $this->bus->expects($this->exactly(3))->method('dispatch')
            ->willReturnCallback(fn (object $m) => new Envelope($m));

        $this->createHandler()($command);
    }

    public function testEmailCommandNotDispatchedForUnverifiedUser(): void
    {
        $this->userRepository = $this->createMock(UserRepositoryInterface::class);
        $this->bus = $this->createMock(MessageBusInterface::class);

        $userId = Uuid::generate();

        $user = User::reconstitute(new UserState(
            id: $userId,
            publicId: new PublicId(),
            name: 'Test',
            email: 'user@baander.app',
            password: 'hashed',
            totpSecretCiphertext: null,
            createdAt: new \DateTimeImmutable(),
            updatedAt: new \DateTimeImmutable(),
        ));

        $this->userRepository->expects($this->once())->method('findByUuid')->with($userId)->willReturn($user);

        $command = new CreateNotificationCommand(
            eventClass: PasswordChanged::class,
            payload: ['user_id' => $userId->toString(), 'email' => 'user@baander.app', 'occurred_at' => '2026-04-19T00:00:00+00:00'],
            eventName: 'user.password_changed',
        );

        // Push and webhook are still dispatched, only email is skipped
        $this->bus->expects($this->exactly(2))->method('dispatch')
            ->willReturnCallback(fn (object $m) => new Envelope($m));

        $this->createHandler()($command);
    }

    public function testAnAccountThatIsGoneGetsNothing(): void
    {
        $this->userRepository = $this->createMock(UserRepositoryInterface::class);
        $this->notificationRepository = $this->createMock(NotificationRepositoryInterface::class);
        $this->bus = $this->createMock(MessageBusInterface::class);

        $userId = Uuid::generate();

        $this->userRepository->expects($this->once())->method('findByUuid')->with($userId)->willReturn(null);

        $command = new CreateNotificationCommand(
            eventClass: PasswordChanged::class,
            payload: ['user_id' => $userId->toString(), 'email' => 'user@baander.app', 'occurred_at' => '2026-04-19T00:00:00+00:00'],
            eventName: 'user.password_changed',
        );

        $this->notificationRepository->expects($this->never())->method('save');
        $this->bus->expects($this->never())->method('dispatch');

        $this->createHandler()($command);
    }

    public function testEmailCommandCarriesTranslationKeysAndParametersInsteadOfText(): void
    {
        $userId = Uuid::generate();
        $this->userRepository = $this->createStub(UserRepositoryInterface::class);
        $this->userRepository->method('findByUuid')->willReturn($this->verifiedUser($userId));

        $emails = [];
        $this->bus->method('dispatch')->willReturnCallback(function (object $m) use (&$emails): Envelope {
            if ($m instanceof SendEmailCommand) {
                $emails[] = $m;
            }

            return new Envelope($m);
        });

        ($this->createHandler())(new CreateNotificationCommand(
            eventClass: PasskeyRegistered::class,
            payload: ['user_id' => $userId->toString(), 'name' => null, 'occurred_at' => '2026-10-07T00:00:00+00:00'],
            eventName: 'user.passkey_registered',
        ));

        $this->assertCount(1, $emails);
        $this->assertSame('user.passkey_registered.title', $emails[0]->titleKey);
        $this->assertSame([], $emails[0]->titleParameters);
        $this->assertSame('user.passkey_registered.body', $emails[0]->bodyKey);
        $this->assertEquals(['name' => new TranslatableParameter('parameter.unknown_passkey_name')], $emails[0]->bodyParameters);
    }

    public function testInAppNotificationStaysEnglishWhateverTheTranslatorLocale(): void
    {
        $this->notificationRepository = $this->createMock(NotificationRepositoryInterface::class);
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            'user.passkey_registered.title' => 'Passkey registered',
            'user.passkey_registered.body' => 'A new passkey "{name}" was registered on your account.',
            'parameter.unknown_passkey_name' => 'Unknown',
        ], 'en', 'notification+intl-icu');
        $translator->addResource('array', [
            'user.passkey_registered.title' => 'Adgangsnøgle registreret',
            'user.passkey_registered.body' => 'En ny adgangsnøgle "{name}" blev registreret på din konto.',
            'parameter.unknown_passkey_name' => 'Ukendt',
        ], 'da', 'notification+intl-icu');
        // A request in Danish may have left the shared translator on its locale.
        $translator->setLocale('da');
        $this->translator = $translator;

        $userId = Uuid::generate();
        $this->bus->method('dispatch')->willReturnCallback(fn (object $m) => new Envelope($m));

        $this->notificationRepository->expects($this->once())->method('save')
            ->with($this->callback(function (Notification $notification): bool {
                $this->assertSame('Passkey registered', $notification->getTitle());
                $this->assertSame('A new passkey "Unknown" was registered on your account.', $notification->getBody());
                $this->assertSame(['title' => [], 'body' => ['name' => 'Unknown'], 'titleKey' => 'user.passkey_registered.title', 'bodyKey' => 'user.passkey_registered.body'], $notification->getParameters());

                return true;
            }));

        ($this->createHandler())(new CreateNotificationCommand(
            eventClass: PasskeyRegistered::class,
            payload: ['user_id' => $userId->toString(), 'name' => null, 'occurred_at' => '2026-10-07T00:00:00+00:00'],
            eventName: 'user.passkey_registered',
        ));
    }

    /** @return iterable<string, array{PartyKind, bool, ?string, string, string}> the party's kind, whether it admits a request, the host's name, and the English title and body */
    public static function partyInvitations(): iterable
    {
        yield 'an invitation to a watch party' => [PartyKind::WatchParty, false, 'Anna', 'Party invitation', 'Anna invited you to their watch party.'];
        yield 'an invitation to a jam' => [PartyKind::Jam, false, 'Anna', 'Party invitation', 'Anna invited you to their jam.'];
        yield 'an admission to a jam' => [PartyKind::Jam, true, 'Anna', 'You can join the party', 'Anna let you into their jam. Open its link to join.'];
        yield 'an invitation whose host is gone' => [PartyKind::WatchParty, false, null, 'Party invitation', 'Someone invited you to their watch party.'];
    }

    #[DataProvider('partyInvitations')]
    public function testAPartyInvitationTellsTheInvitedUserInTheAppAndByPush(PartyKind $kind, bool $admitted, ?string $host, string $title, string $body): void
    {
        $this->notificationRepository = $this->createMock(NotificationRepositoryInterface::class);
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', dirname(__DIR__, 5) . '/translations/notification+intl-icu.en.yaml', 'en', 'notification+intl-icu');
        $this->translator = $translator;
        $dispatched = [];
        $this->bus->method('dispatch')->willReturnCallback(function (object $message) use (&$dispatched): Envelope {
            $dispatched[] = $message;

            return new Envelope($message);
        });
        $userId = Uuid::generate();
        $party = new PublicId();
        $event = new PartyInvitationIssued(Uuid::generate(), $party, $userId, $kind, $host, $admitted);

        $this->notificationRepository->expects($this->once())->method('save')
            ->with($this->callback(function (Notification $notification) use ($userId, $party, $title, $body): bool {
                $this->assertTrue($notification->getUserId()->equals($userId));
                $this->assertSame(NotificationCategory::Party, $notification->getCategory());
                $this->assertSame('party.invited', $notification->getEventType());
                $this->assertSame($title, $notification->getTitle());
                $this->assertSame($body, $notification->getBody());
                $this->assertSame(['party_id' => $party->toString()], $notification->getReferenceData());

                return true;
            }));

        ($this->createHandler())(new CreateNotificationCommand(
            eventClass: PartyInvitationIssued::class,
            payload: $event->toPayload(),
            eventName: $event->eventName(),
        ));

        $pushes = array_values(array_filter($dispatched, static fn (object $message): bool => $message instanceof SendPushCommand));
        $this->assertCount(1, $pushes);
        $this->assertSame(NotificationCategory::Party, $pushes[0]->category);
        $this->assertSame($body, $pushes[0]->body);
    }

    private function verifiedUser(Uuid $userId): User
    {
        return $this->user($userId, isVerified: true);
    }

    private function user(Uuid $userId, bool $isVerified): User
    {
        return User::reconstitute(new UserState(
            id: $userId,
            publicId: new PublicId(),
            name: 'Test',
            email: 'user@baander.app',
            password: 'hashed',
            totpSecretCiphertext: null,
            createdAt: new \DateTimeImmutable(),
            updatedAt: new \DateTimeImmutable(),
            emailVerifiedAt: $isVerified ? new \DateTimeImmutable('-1 day') : null,
        ));
    }
}
