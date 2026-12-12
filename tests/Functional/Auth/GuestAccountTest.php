<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Domain\Event\Passkey\PasskeyRegistered;
use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Auth\Domain\Model\User;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Notification\Application\DTO\CreateNotificationCommand;
use App\Notification\Application\Handler\CreateNotificationHandler;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Super admins create guest accounts, extend them and issue their setup links through the
 * admin API and the matching app:user:guest:* commands. A guest is a verified account with
 * only the user role and no email address until they choose one, and it is disabled once its
 * expiry has passed.
 */
final class GuestAccountTest extends TestCase
{
    use SetsUpGuests;

    private const string PATH = '/api/admin/users';

    public function testASuperAdminCreatesAVerifiedUserOnlyGuestWithoutAnAddress(): void
    {
        $library = $this->createLibrary();

        $created = $this->assertJsonResponse($this->authenticatedRequest('POST', self::PATH . '/guests', $this->createSuperAdminUser(), [
            'name' => 'Cleo',
            'expiry' => 'week',
            'libraries' => [$library->getSlug()],
        ]), 201, 'data')['data'];

        $guest = $created['user'];
        self::assertSame('Cleo', $guest['name']);
        self::assertTrue($guest['guest']);
        self::assertNull($guest['email']);
        self::assertNotNull($guest['emailVerifiedAt'], 'A guest is verified, so the member routes answer it.');
        self::assertSame(['ROLE_USER'], $guest['roles']);
        self::assertEqualsWithDelta(time() + 7 * 86400, new \DateTimeImmutable($guest['guestExpiresAt'])->getTimestamp(), 60);
        self::assertStringContainsString('/guest-setup#token=', $created['setupUrl']);
        self::assertEqualsWithDelta(time() + 86400, new \DateTimeImmutable($created['setupLinkExpiresAt'])->getTimestamp(), 60);
        self::assertSame([$library->getId()->toString()], $this->grantedLibraries($guest['publicId']));
    }

    public function testAGuestThatNeverExpiresHasNoExpiry(): void
    {
        $link = $this->createGuest(GuestAccountExpiry::Never);

        self::assertTrue($link->user->isGuest());
        self::assertNull($link->user->getGuestExpiresAt());
    }

    public function testAnUnknownLibraryCreatesNoGuest(): void
    {
        $name = 'Guest ' . bin2hex(random_bytes(4));

        $refused = $this->authenticatedRequest('POST', self::PATH . '/guests', $this->createSuperAdminUser(), [
            'name' => $name,
            'expiry' => 'day',
            'libraries' => ['no-such-library'],
        ]);

        $this->assertJsonResponse($refused, 404, 'error');
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT count(*) FROM users WHERE name = ?', [$name]));
    }

    public function testAnAdministratorWhoIsNotASuperAdminCannotCreateAGuest(): void
    {
        $refused = $this->authenticatedRequest('POST', self::PATH . '/guests', $this->createAdminUser(), ['name' => 'Cleo', 'expiry' => 'day']);

        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());
    }

    public function testTheProfileAndTheAdminListShowGuestStatusAndExpiry(): void
    {
        $link = $this->createGuest(GuestAccountExpiry::Day);
        $member = $this->createTestUser();
        $expiresAt = $link->user->getGuestExpiresAt()?->format(\DateTimeInterface::ATOM);
        self::assertIsString($expiresAt);

        $profile = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/auth/me', $link->user), 200, 'data')['data'];
        $memberProfile = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/auth/me', $member), 200, 'data')['data'];
        self::assertSame([true, $expiresAt], [$profile['guest'], $profile['guestExpiresAt']]);
        self::assertSame([false, null], [$memberProfile['guest'], $memberProfile['guestExpiresAt']]);

        $listed = $this->assertJsonResponse($this->authenticatedRequest('GET', self::PATH . '?limit=100', $this->createSuperAdminUser()), 200, 'data')['data'];
        $byId = array_column($listed, null, 'publicId');
        self::assertSame([true, $expiresAt], [$byId[$link->user->getPublicId()->toString()]['guest'], $byId[$link->user->getPublicId()->toString()]['guestExpiresAt']]);
        self::assertSame([false, null], [$byId[$member->getPublicId()->toString()]['guest'], $byId[$member->getPublicId()->toString()]['guestExpiresAt']]);
    }

    public function testExtendingCountsFromTheLaterOfNowAndTheCurrentExpiry(): void
    {
        $link = $this->createGuest(GuestAccountExpiry::Day);
        $current = $link->user->getGuestExpiresAt();
        self::assertNotNull($current);

        $extended = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', $this->userPath($link->user) . '/extend', $this->createSuperAdminUser(), ['expiry' => 'week']),
            200,
            'data',
        )['data'];
        self::assertSame($current->modify('+7 days')->format(\DateTimeInterface::ATOM), $extended['guestExpiresAt']);

        $this->expire($link->user);
        $renewed = $this->command('app:user:guest:extend');
        self::assertSame(Command::SUCCESS, $renewed->execute(['identifier' => $link->user->getPublicId()->toString(), 'expiry' => 'day', '--json' => true]), $renewed->getDisplay());
        $printed = json_decode($renewed->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(array_keys($extended), array_keys($printed), 'The CLI prints the API data.');
        self::assertEqualsWithDelta(time() + 86400, new \DateTimeImmutable($printed['guestExpiresAt'])->getTimestamp(), 60, 'An expiry in the past counts from now.');

        $never = $this->command('app:user:guest:extend');
        self::assertSame(Command::SUCCESS, $never->execute(['identifier' => $link->user->getPublicId()->toString(), 'expiry' => 'never']), $never->getDisplay());
        self::assertNull($this->stored($link->user)->getGuestExpiresAt());
    }

    public function testOnlyAGuestCanBeExtended(): void
    {
        $member = $this->createTestUser();

        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->userPath($member) . '/extend', $this->createSuperAdminUser(), ['expiry' => 'week']), 409, 'error');
        $cli = $this->command('app:user:guest:extend');
        self::assertSame(Command::FAILURE, $cli->execute(['identifier' => (string) $member->getEmail(), 'expiry' => 'week']));
    }

    public function testTheExpiryCommandDisablesOnlyGuestsWhoseExpiryHasPassed(): void
    {
        $expired = $this->createGuest(GuestAccountExpiry::Day)->user;
        $current = $this->createGuest(GuestAccountExpiry::Day)->user;
        $unlimited = $this->createGuest(GuestAccountExpiry::Never)->user;
        $member = $this->createTestUser();
        $this->expire($expired);

        $tester = $this->command('app:user:guest:expire');

        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());
        self::assertStringContainsString('Disabled 1 expired guest account', $tester->getDisplay());
        self::assertTrue($this->stored($expired)->isDisabled());
        self::assertFalse($this->stored($current)->isDisabled());
        self::assertFalse($this->stored($unlimited)->isDisabled());
        self::assertFalse($this->stored($member)->isDisabled());
        self::assertSame(Command::SUCCESS, $this->command('app:user:guest:expire')->execute([]), 'A second run finds nothing left to disable.');
    }

    public function testAssigningAnAdminRoleToAGuestIsRefused(): void
    {
        $guest = $this->createGuest()->user;

        $this->assertJsonResponse(
            $this->authenticatedRequest('POST', $this->userPath($guest) . '/roles', $this->createSuperAdminUser(), ['roles' => ['ROLE_USER', 'ROLE_ADMIN']]),
            422,
            'error',
        );
        $cli = $this->command('app:user:roles');
        self::assertSame(Command::INVALID, $cli->execute(['identifier' => $guest->getPublicId()->toString(), 'roles' => ['ROLE_USER', 'ROLE_SUPER_ADMIN']]), $cli->getDisplay());

        self::assertSame(['ROLE_USER'], $this->stored($guest)->getRoles());
    }

    public function testTheCliCreatesAGuestAndIssuesItsLinkAsTheApiDoes(): void
    {
        $library = $this->createLibrary();
        $create = $this->command('app:user:guest:create');

        self::assertSame(Command::SUCCESS, $create->execute(['name' => 'Ben', 'expiry' => 'month', '--library' => [$library->getSlug()], '--json' => true]), $create->getDisplay());

        $created = json_decode($create->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $viaApi = $this->assertJsonResponse($this->authenticatedRequest('POST', self::PATH . '/guests', $this->createSuperAdminUser(), ['name' => 'Ben', 'expiry' => 'month']), 201, 'data')['data'];
        self::assertSame(array_keys($viaApi), array_keys($created), 'The CLI prints the API data.');
        self::assertSame(array_keys($viaApi['user']), array_keys($created['user']));
        self::assertTrue($created['user']['guest']);
        self::assertSame([$library->getId()->toString()], $this->grantedLibraries($created['user']['publicId']));
        $this->assertJsonResponse($this->inspectSetupToken(self::setupToken($created['setupUrl'])), 200, 'data');

        $link = $this->command('app:user:guest:link');
        self::assertSame(Command::SUCCESS, $link->execute(['identifier' => $created['user']['publicId'], '--force' => true, '--json' => true]), $link->getDisplay());
        $reissued = json_decode($link->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(array_keys($viaApi), array_keys($reissued));
        self::assertSetupRefused($this->inspectSetupToken(self::setupToken($created['setupUrl'])), 'invalid');
        $this->assertJsonResponse($this->inspectSetupToken(self::setupToken($reissued['setupUrl'])), 200, 'data');
    }

    public function testTheCliAsksBeforeReplacingAGuestsSignIn(): void
    {
        $link = $this->createGuest();

        $tester = $this->command('app:user:guest:link');

        self::assertSame(Command::INVALID, $tester->execute(['identifier' => $link->user->getPublicId()->toString()], ['interactive' => false]));
        $this->assertJsonResponse($this->inspectSetupToken(self::setupToken($link->url)), 200, 'data');
    }

    public function testAGuestWithoutAnAddressGetsInAppAndPushNotificationsAndNoEmail(): void
    {
        $guest = $this->createGuest()->user;
        $handler = static::getContainer()->get(CreateNotificationHandler::class);
        self::assertInstanceOf(CreateNotificationHandler::class, $handler);

        $handler(new CreateNotificationCommand(PasskeyRegistered::class, [
            'user_id' => $guest->getId()->toString(),
            'passkey_id' => Uuid::generate()->toString(),
            'credential_id' => 'credential-' . bin2hex(random_bytes(4)),
            'name' => 'Guest phone',
            'occurred_at' => '2026-12-12T12:00:00+00:00',
        ], 'user.passkey_registered'));

        $connection = $this->entityManager->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM notifications WHERE user_id = ?', [$guest->getId()->toString()]));
        $queued = static fn (string $channel): int => (int) $connection->fetchOne(
            'SELECT count(*) FROM domain_event_outbox_delivery WHERE channel = ? AND strpos(payload::text, ?) > 0',
            [$channel, $guest->getId()->toString()],
        );
        self::assertSame(1, $queued('push'));
        self::assertSame(0, $queued('email'));
    }

    private function createLibrary(): LibraryEntity
    {
        $library = new LibraryEntity(
            name: 'Guest library ' . bin2hex(random_bytes(4)),
            slug: 'guest-' . bin2hex(random_bytes(4)),
            path: '/music/guest',
            type: 'music',
            filesystemType: 'local',
        );
        $this->entityManager->persist($library);
        $this->entityManager->flush();

        return $library;
    }

    /** @return list<string> the UUIDs of the libraries the user may see */
    private function grantedLibraries(string $publicId): array
    {
        /** @var list<string> */
        return $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT a.library_id FROM user_library_access a JOIN users u ON u.id = a.user_id WHERE u.public_id = ?',
            [$publicId],
        );
    }

    private function expire(User $guest): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE users SET guest_expires_at = now() - interval '1 minute' WHERE id = ?",
            [$guest->getId()->toString()],
        );
        $this->entityManager->clear();
    }

    private function userPath(User $user): string
    {
        return self::PATH . '/' . $user->getPublicId()->toString();
    }

    private function stored(User $user): User
    {
        $this->entityManager->clear();
        $stored = $this->userRepository->findByUuid($user->getId());
        self::assertNotNull($stored);

        return $stored;
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester((new Application($this->client->getKernel()))->find($name));
    }
}
