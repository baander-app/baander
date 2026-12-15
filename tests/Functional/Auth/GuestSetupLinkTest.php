<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\Passkey\PasskeyRepositoryInterface;
use App\Shared\Application\Http\BaanderHeader;
use App\Tests\Functional\TestCase;
use Symfony\Component\Mime\Email;

/**
 * A guest's setup link: inspecting it spends nothing, a passkey or a password spends it and
 * signs the guest in, and it stops working once used, after 24 hours or when a new link
 * replaces it.
 */
final class GuestSetupLinkTest extends TestCase
{
    use SetsUpGuests;

    private const string GUEST_PASSWORD = 'guest-password-123';

    private const string VERIFY_LINK_PATTERN = '~/verify-email#token=([0-9a-f]{64})~';

    /**
     * A chat preview fetches the link, the friend opens it an hour later, sets a passkey and is
     * signed in; the same link then shows that it has been used.
     */
    public function testInspectingSpendsNothingAndAPasskeySetupSignsTheGuestInOnce(): void
    {
        $link = $this->createGuest();
        $token = self::setupToken($link->url);

        foreach ([1, 2] as $visit) {
            $inspected = $this->assertJsonResponse($this->inspectSetupToken($token), 200, 'data')['data'];
            self::assertSame('Party guest', $inspected['name'], 'Visit ' . $visit);
        }

        $setup = $this->setUpGuestPasskey($link->user, $token);

        $session = $this->assertJsonResponse($setup, 200, 'data')['data'];
        self::assertIsString($session['accessToken']);
        self::assertIsString($session['refreshToken']);
        self::assertSame($link->user->getPublicId()->toString(), $session['user']['publicId']);
        self::assertTrue($session['user']['guest']);
        self::assertIsString($setup->headers->get('DPoP-Nonce'), 'The answer carries the nonce for the next proof.');
        self::assertCount(1, $this->passkeys()->forUser($link->user->getId()));
        self::assertSetupRefused($this->inspectSetupToken($token), 'used');
        self::assertSetupRefused($this->guestPasskeyOptions($token), 'used');
        self::assertSetupRefused($this->setUpGuestPassword($token, ['email' => $this->address(), 'password' => self::GUEST_PASSWORD]), 'used');
    }

    /**
     * A new link removes the password a guest set up but keeps the pending address, so only the
     * profile's own word tells that the guest who then sets a passkey has no password.
     */
    public function testTheProfileSaysWhetherTheAccountHoldsAPassword(): void
    {
        $member = $this->createTestUser();
        $link = $this->createGuest();
        $passwordSetup = $this->setUpGuestPassword(self::setupToken($link->url), ['email' => $this->address(), 'password' => self::GUEST_PASSWORD]);
        self::assertTrue($this->assertJsonResponse($passwordSetup, 200, 'data')['data']['user']['hasPassword']);

        $issued = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', '/api/admin/users/' . $link->user->getPublicId()->toString() . '/setup-link', $this->createSuperAdminUser()),
            200,
            'data',
        )['data'];
        $passkeySetup = $this->setUpGuestPasskey($link->user, self::setupToken($issued['setupUrl']));

        self::assertFalse($this->assertJsonResponse($passkeySetup, 200, 'data')['data']['user']['hasPassword']);
        $guestProfile = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/auth/me', $link->user), 200, 'data')['data'];
        self::assertSame([false, true], [$guestProfile['hasPassword'], $guestProfile['guest']]);
        self::assertIsString($guestProfile['pendingEmail']);
        self::assertTrue($this->assertJsonResponse($this->authenticatedRequest('GET', '/api/auth/me', $member), 200, 'data')['data']['hasPassword']);
    }

    public function testOnlyTheTokensSha256HashIsStored(): void
    {
        $link = $this->createGuest();
        $token = self::setupToken($link->url);

        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $token, '32 random bytes, hex-encoded.');
        self::assertSame(
            [hash('sha256', $token)],
            $this->entityManager->getConnection()->fetchFirstColumn('SELECT token_hash FROM guest_setup_tokens WHERE user_id = ?', [$link->user->getId()->toString()]),
        );
    }

    public function testATokenOlderThanADayAnswersExpired(): void
    {
        $link = $this->createGuest();
        $token = self::setupToken($link->url);
        $issuedFor = $link->expiresAt->getTimestamp() - time();
        self::assertEqualsWithDelta(24 * 3600, $issuedFor, 60, 'A link is valid for 24 hours.');

        $this->entityManager->getConnection()->executeStatement(
            "UPDATE guest_setup_tokens SET created_at = created_at - interval '25 hours', expires_at = expires_at - interval '25 hours' WHERE user_id = ?",
            [$link->user->getId()->toString()],
        );

        self::assertSetupRefused($this->inspectSetupToken($token), 'expired');
        self::assertSetupRefused($this->guestPasskeyOptions($token), 'expired');
        self::assertSetupRefused($this->setUpGuestPassword($token, ['email' => $this->address(), 'password' => self::GUEST_PASSWORD]), 'expired');
        self::assertNull($this->storedPassword($link->user));
    }

    public function testANewLinkInvalidatesTheOldOne(): void
    {
        $link = $this->createGuest();
        $old = self::setupToken($link->url);

        $issued = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', '/api/admin/users/' . $link->user->getPublicId()->toString() . '/setup-link', $this->createSuperAdminUser()),
            200,
            'data',
        )['data'];
        $new = self::setupToken($issued['setupUrl']);

        self::assertNotSame($old, $new);
        self::assertSetupRefused($this->inspectSetupToken($old), 'invalid');
        $this->assertJsonResponse($this->inspectSetupToken($new), 200, 'data');
        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM guest_setup_tokens WHERE user_id = ?',
            [$link->user->getId()->toString()],
        ), 'One link is outstanding per guest.');
    }

    public function testTheLinkOfAGuestWhoseExpiryPassedAnswersInvalidBeforeTheSweep(): void
    {
        $link = $this->createGuest();
        $token = self::setupToken($link->url);
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE users SET guest_expires_at = now() - interval '1 minute' WHERE id = ?",
            [$link->user->getId()->toString()],
        );
        $this->entityManager->clear();

        self::assertSetupRefused($this->inspectSetupToken($token), 'invalid');
        self::assertSetupRefused($this->guestPasskeyOptions($token), 'invalid');
        self::assertSetupRefused($this->setUpGuestPassword($token, ['email' => $this->address(), 'password' => self::GUEST_PASSWORD]), 'invalid');
        self::assertNull($this->storedPassword($link->user));
    }

    public function testAnUnknownTokenAnswersInvalid(): void
    {
        $unknown = bin2hex(random_bytes(32));

        self::assertSetupRefused($this->inspectSetupToken($unknown), 'invalid');
    }

    public function testASetupLinkIsIssuedOnlyForAGuest(): void
    {
        $member = $this->createTestUser();

        $refused = $this->authenticatedRequest('POST', '/api/admin/users/' . $member->getPublicId()->toString() . '/setup-link', $this->createSuperAdminUser());

        $this->assertJsonResponse($refused, 409, 'error');
        self::assertNotNull($this->storedPassword($member), 'The member keeps their password.');
    }

    public function testPasswordSetupWithoutAnEmailAddressIsRefusedAndSpendsNothing(): void
    {
        $link = $this->createGuest();
        $token = self::setupToken($link->url);

        foreach ([['password' => self::GUEST_PASSWORD], ['email' => '', 'password' => self::GUEST_PASSWORD], ['email' => 'not an address', 'password' => self::GUEST_PASSWORD]] as $fields) {
            $this->assertJsonResponse($this->setUpGuestPassword($token, $fields), 422, 'error');
        }

        self::assertNull($this->storedPassword($link->user));
        $this->assertJsonResponse($this->inspectSetupToken($token), 200, 'data');
    }

    /**
     * The address is held as pending and sent the verification link either way, so the answer
     * tells nobody whether another account uses it; the taken address's link then fails.
     */
    public function testSetupWithATakenAddressAnswersAsWithAFreeOne(): void
    {
        $owner = $this->createTestUser();
        $free = $this->address();
        $freeGuest = $this->createGuest();
        $takenGuest = $this->createGuest();

        $freeSetup = $this->setUpGuestPassword(self::setupToken($freeGuest->url), ['email' => $free, 'password' => self::GUEST_PASSWORD]);
        $takenSetup = $this->setUpGuestPassword(self::setupToken($takenGuest->url), ['email' => (string) $owner->getEmail(), 'password' => self::GUEST_PASSWORD]);

        $freeUser = $this->assertJsonResponse($freeSetup, 200, 'data')['data']['user'];
        $takenUser = $this->assertJsonResponse($takenSetup, 200, 'data')['data']['user'];
        self::assertSame(array_keys($freeUser), array_keys($takenUser));
        self::assertSame([null, $free], [$freeUser['email'], $freeUser['pendingEmail']]);
        self::assertSame([null, $owner->getEmail()], [$takenUser['email'], $takenUser['pendingEmail']]);
        $messages = $this->getMailerMessages();
        self::assertCount(2, $messages);
        self::assertInstanceOf(Email::class, $messages[1]);
        self::assertSame($owner->getEmail(), $messages[1]->getTo()[0]->getAddress());

        self::assertSame(1, preg_match(self::VERIFY_LINK_PATTERN, (string) $messages[1]->getTextBody(), $matches));
        $this->client->request('POST', '/api/auth/email/verify', [], [], [
            'CONTENT_TYPE' => 'application/json',
            BaanderHeader::TestUserId->serverKey() => $takenGuest->user->getId()->toString(),
        ], json_encode(['token' => $matches[1]], JSON_THROW_ON_ERROR));
        $this->assertJsonResponse($this->client->getResponse(), 400, 'error');
        self::assertNull(
            $this->entityManager->getConnection()->fetchOne('SELECT email FROM users WHERE id = ?', [$takenGuest->user->getId()->toString()]),
            'The guest gets no address another account uses.',
        );
    }

    private function address(): string
    {
        return 'guest-' . bin2hex(random_bytes(6)) . '@baander.app';
    }

    private function passkeys(): PasskeyRepositoryInterface
    {
        $passkeys = static::getContainer()->get(PasskeyRepositoryInterface::class);
        self::assertInstanceOf(PasskeyRepositoryInterface::class, $passkeys);

        return $passkeys;
    }

    private function storedPassword(User $user): ?string
    {
        $password = $this->entityManager->getConnection()->fetchOne('SELECT password FROM users WHERE id = ?', [$user->getId()->toString()]);
        self::assertTrue($password === null || is_string($password));

        return $password;
    }
}
