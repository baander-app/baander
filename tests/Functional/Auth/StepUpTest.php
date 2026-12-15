<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Application\Exception\PasskeyChallengeUnavailableException;
use App\Auth\Application\Port\PasskeyChallengeStoreInterface;
use App\Auth\Domain\Model\Passkey\Passkey;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\Passkey\PasskeyRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\WebAuthnTestCredential;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Changing one's own email or password, starting TOTP setup, turning TOTP off, and adding or
 * removing a passkey each need the current password, plus a current TOTP code when TOTP is on,
 * or instead an assertion from one of the account's passkeys that verified the user. Every
 * mismatch gets one answer, and the attempts are limited per account.
 */
final class StepUpTest extends RateLimitTestCase
{
    use EnrolsTotp;

    private const string PASSWORD = 'password123';

    public function testWithTotpOnTheRightPasswordWithoutACodeGetsTheAnswerOfAWrongPassword(): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);
        $address = $user->getEmail();

        $noCode = $this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'currentPassword' => self::PASSWORD]);
        $wrongPassword = $this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'currentPassword' => 'not-the-password', 'totpCode' => self::currentTotpCode()]);

        $this->assertStepUpFailed($noCode);
        self::assertSame($noCode->getContent(), $wrongPassword->getContent());
        $this->entityManager->clear();
        self::assertSame($address, $this->userRepository->findByUuid($user->getId())?->getEmail());
    }

    public function testTheRightPasswordAndCodeRecordAPendingEmailChange(): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);
        $address = $this->uniqueEmail();

        $response = $this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $address, 'currentPassword' => self::PASSWORD, 'totpCode' => self::currentTotpCode()]);

        $this->assertJsonResponse($response, 202, 'data');
        $this->entityManager->clear();
        $stored = $this->userRepository->findByUuid($user->getId());
        self::assertNotNull($stored);
        self::assertSame($user->getEmail(), $stored->getEmail());
        self::assertSame($address, $stored->getPendingEmail());
    }

    public function testACodeConfirmsOneChangeOnly(): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);
        $code = self::currentTotpCode();

        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'currentPassword' => self::PASSWORD, 'totpCode' => $code]), 202);

        $this->assertStepUpFailed($this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'currentPassword' => self::PASSWORD, 'totpCode' => $code]));
    }

    public function testAnEmailChangeWithoutThePasswordIsInvalid(): void
    {
        $user = $this->createTestUser();

        $response = $this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail()]);

        $error = $this->assertJsonResponse($response, 422, 'error');
        self::assertArrayHasKey('currentPassword', $error['error']['details'] ?? []);
    }

    public function testTotpSetupNeedsThePassword(): void
    {
        $user = $this->createTestUser();

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/auth/totp/setup', $user), 422);
        $this->assertStepUpFailed($this->authenticatedRequest('POST', '/api/auth/totp/setup', $user, ['currentPassword' => 'not-the-password']));
        $data = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/auth/totp/setup', $user, ['currentPassword' => self::PASSWORD]), 200, 'data');
        self::assertNotSame('', $data['data']['secret']);
    }

    public function testPasskeyOptionsNeedThePasswordAndTheCode(): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/auth/passkey/options', $user), 422);
        $this->assertStepUpFailed($this->authenticatedRequest('POST', '/api/auth/passkey/options', $user, ['currentPassword' => self::PASSWORD]));
        $data = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/auth/passkey/options', $user, ['currentPassword' => self::PASSWORD, 'totpCode' => self::currentTotpCode()]), 200, 'data');
        self::assertIsString($data['data']['challengeKey']);
    }

    public function testAChallengeIssuedToOneUserIsRefusedAtAnotherUsersRegistration(): void
    {
        $owner = $this->createTestUser();
        $other = $this->createTestUser();
        $options = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/auth/passkey/options', $owner, ['currentPassword' => self::PASSWORD]), 200, 'data');

        $response = $this->authenticatedRequest('POST', '/api/auth/passkey/register', $other, [
            'challengeKey' => $options['data']['challengeKey'],
            'response' => ['clientDataJSON' => 'e30', 'attestationObject' => 'oA'],
            'name' => 'Borrowed challenge',
        ]);

        $this->assertJsonResponse($response, 400, 'error');
    }

    public function testAnUnverifiedAddressCannotStartTotpSetupOrPasskeyRegistration(): void
    {
        $user = $this->createTestUser(verified: false);

        foreach (['/api/auth/totp/setup', '/api/auth/passkey/options'] as $path) {
            $error = $this->assertJsonResponse($this->authenticatedRequest('POST', $path, $user, ['currentPassword' => self::PASSWORD]), 403, 'error');
            self::assertSame('email_unverified', $error['error']['details']['reason'] ?? null, $path);
            self::assertSame('Verify your email address first.', $error['error']['message'], $path);
        }
    }

    public function testTheLimitCountsAttemptsPerAccountAcrossAddresses(): void
    {
        $user = $this->createTestUser();
        $userId = $user->getId()->toString();
        $this->trackLimiter('auth_step_up_user', $userId);
        // The test environment sets every limit to 10000; leave one attempt.
        self::assertTrue($this->limiter('auth_step_up_user')->create($userId)->consume(9999)->isAccepted());

        $failed = $this->requestFrom('198.51.100.40', 'PUT', '/api/auth/me/email', $userId, ['email' => $this->uniqueEmail(), 'currentPassword' => 'not-the-password']);
        $limited = $this->requestFrom('198.51.100.41', 'PUT', '/api/auth/me/email', $userId, ['email' => $this->uniqueEmail(), 'currentPassword' => self::PASSWORD]);

        $this->assertStepUpFailed($failed);
        $this->assertTooManyRequests($limited);
        $this->entityManager->clear();
        self::assertSame($user->getEmail(), $this->userRepository->findByUuid($user->getId())?->getEmail());
    }

    public function testTurningTotpOffWithTheCodeAloneIsRefusedAndTotpStaysOn(): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);

        $codeAlone = $this->authenticatedRequest('POST', '/api/auth/totp/disable', $user, ['totpCode' => self::currentTotpCode()]);
        $wrongPassword = $this->authenticatedRequest('POST', '/api/auth/totp/disable', $user, ['currentPassword' => 'not-the-password', 'totpCode' => self::currentTotpCode()]);

        $this->assertStepUpFailed($codeAlone);
        self::assertSame($codeAlone->getContent(), $wrongPassword->getContent());
        self::assertTrue($this->storedUser($user)->hasTotp());
    }

    public function testThePasswordAndTheCodeTurnTotpOff(): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);

        $response = $this->authenticatedRequest('POST', '/api/auth/totp/disable', $user, ['currentPassword' => self::PASSWORD, 'totpCode' => self::currentTotpCode()]);

        $data = $this->assertJsonResponse($response, 200, 'data');
        self::assertSame('Two-factor authentication turned off.', $data['data']['message']);
        self::assertFalse($this->storedUser($user)->hasTotp());
    }

    public function testTurningTotpOffWhileItIsOffIsRefusedWithoutSpendingAnAttempt(): void
    {
        $user = $this->createTestUser();
        $userId = $user->getId()->toString();
        $this->leaveOneStepUpAttempt($userId);

        $refused = $this->requestFrom('198.51.100.150', 'POST', '/api/auth/totp/disable', $userId, ['currentPassword' => self::PASSWORD, 'totpCode' => '123456']);
        $lastAttempt = $this->requestFrom('198.51.100.150', 'PUT', '/api/auth/me/email', $userId, ['email' => $this->uniqueEmail(), 'currentPassword' => 'not-the-password']);

        $error = $this->assertJsonResponse($refused, 400, 'error');
        self::assertSame('Two-factor authentication is not on for this account.', $error['error']['message']);
        $this->assertStepUpFailed($lastAttempt);
    }

    public function testWithTotpOnAPasswordChangeWithoutTheCodeGetsTheAnswerOfAWrongPassword(): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);

        $noCode = $this->authenticatedRequest('PUT', '/api/auth/me/password', $user, ['currentPassword' => self::PASSWORD, 'newPassword' => 'changed-password-1']);
        $wrongPassword = $this->authenticatedRequest('PUT', '/api/auth/me/password', $user, ['currentPassword' => 'not-the-password', 'newPassword' => 'changed-password-2', 'totpCode' => self::currentTotpCode()]);

        $this->assertStepUpFailed($noCode);
        self::assertSame($noCode->getContent(), $wrongPassword->getContent());
        self::assertTrue(password_verify(self::PASSWORD, $this->storedUser($user)->getPassword()), 'The password stays the same.');
    }

    public function testThePasswordAndTheCodeChangeThePassword(): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);

        $response = $this->authenticatedRequest('PUT', '/api/auth/me/password', $user, ['currentPassword' => self::PASSWORD, 'newPassword' => 'changed-password-3', 'totpCode' => self::currentTotpCode()]);

        $this->assertJsonResponse($response, 200, 'data');
        self::assertTrue(password_verify('changed-password-3', $this->storedUser($user)->getPassword()));
    }

    public function testRemovingAPasskeyNeedsThePasswordAndTheCode(): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);
        $passkey = $this->storePasskey($user);
        $path = '/api/auth/passkey/' . $passkey->getPublicId()->toString();

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $path, $user), 422);
        $this->assertStepUpFailed($this->authenticatedRequest('DELETE', $path, $user, ['currentPassword' => self::PASSWORD]));
        self::assertNotNull($this->passkeys()->ofId($passkey->getId()), 'The passkey stays.');

        $data = $this->assertJsonResponse($this->authenticatedRequest('DELETE', $path, $user, ['currentPassword' => self::PASSWORD, 'totpCode' => self::currentTotpCode()]), 200, 'data');

        self::assertSame('Passkey deleted successfully.', $data['data']['message']);
        $this->entityManager->clear();
        self::assertNull($this->passkeys()->ofId($passkey->getId()));
        self::assertSame(['user.passkey_deleted'], $this->recordedEvents($user, 'user.passkey_deleted'));
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function stepUpRoutes(): iterable
    {
        yield 'turning TOTP off' => ['POST', '/api/auth/totp/disable', []];
        yield 'changing the password' => ['PUT', '/api/auth/me/password', ['newPassword' => 'changed-password-4']];
        yield 'removing a passkey' => ['DELETE', '/api/auth/passkey/{passkey}', []];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('stepUpRoutes')]
    public function testTheLimitCoversEveryCredentialChange(string $method, string $path, array $change): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);
        $path = str_replace('{passkey}', $this->storePasskey($user)->getPublicId()->toString(), $path);
        $userId = $user->getId()->toString();
        $this->leaveOneStepUpAttempt($userId);

        $failed = $this->requestFrom('198.51.100.151', $method, $path, $userId, [...$change, 'currentPassword' => 'not-the-password', 'totpCode' => self::currentTotpCode()]);
        $limited = $this->requestFrom('198.51.100.152', $method, $path, $userId, [...$change, 'currentPassword' => self::PASSWORD, 'totpCode' => self::currentTotpCode()]);

        $this->assertStepUpFailed($failed);
        $this->assertTooManyRequests($limited);
        self::assertTrue($this->storedUser($user)->hasTotp());
    }

    public function testAPasskeyOnlyGuestChangesItsEmailWithAPasskey(): void
    {
        $guest = User::createGuest('Passkey guest', null);
        $this->userRepository->save($guest);
        $credential = $this->storeCredential($guest);
        $address = $this->uniqueEmail();

        $options = $this->stepUpOptions($guest);
        $response = $this->authenticatedRequest('PUT', '/api/auth/me/email', $guest, ['email' => $address, 'passkey' => $this->passkeyProof($options, $credential)]);

        self::assertSame('required', $options['options']['userVerification']);
        self::assertSame([$credential->passkey()->getCredentialId()], array_column($options['options']['allowCredentials'], 'id'));
        $this->assertJsonResponse($response, 202, 'data');
        self::assertSame($address, $this->storedUser($guest)->getPendingEmail());
    }

    public function testAPasskeyStepUpRecordsTheSignatureCounter(): void
    {
        $user = $this->createTestUser();
        $credential = $this->storeCredential($user);

        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'passkey' => $this->passkeyProof($this->stepUpOptions($user), $credential)]), 202);

        $this->entityManager->clear();
        self::assertSame(1, $this->passkeys()->ofCredentialId($credential->passkey()->getCredentialId())?->getCounter());
    }

    /**
     * An authenticator may leave the user handle out of an assertion for options that list its
     * credential; the change was asked for by a signed-in user, so the account is known.
     */
    public function testAnAssertionWithoutAUserHandleConfirmsAChange(): void
    {
        $user = $this->createTestUser();
        $credential = $this->storeCredential($user);
        $proof = $this->passkeyProof($this->stepUpOptions($user), $credential);
        unset($proof['response']['response']['userHandle']);

        $response = $this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'passkey' => $proof]);

        $this->assertJsonResponse($response, 202, 'data');
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, int}> */
    public static function passkeyStepUpRoutes(): iterable
    {
        yield 'changing the email' => ['PUT', '/api/auth/me/email', ['email' => 'step-up-passkey@baander.app'], 202];
        yield 'changing the password' => ['PUT', '/api/auth/me/password', ['newPassword' => 'changed-password-5'], 200];
        yield 'starting TOTP setup' => ['POST', '/api/auth/totp/setup', [], 200];
        yield 'turning TOTP off' => ['POST', '/api/auth/totp/disable', [], 200];
        yield 'adding a passkey' => ['POST', '/api/auth/passkey/options', [], 200];
        yield 'removing a passkey' => ['DELETE', '/api/auth/passkey/{passkey}', [], 200];
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function stepUpChanges(): iterable
    {
        foreach (self::passkeyStepUpRoutes() as $name => [$method, $path, $change]) {
            yield $name => [$method, $path, $change];
        }
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('passkeyStepUpRoutes')]
    public function testAPasskeyConfirmsEveryStepUpChange(string $method, string $path, array $change, int $status): void
    {
        $user = $this->createTestUser();
        if ($path === '/api/auth/totp/disable') {
            $this->enrolTotp($user);
        }
        $credential = $this->storeCredential($user);
        $path = str_replace('{passkey}', $this->storePasskey($user)->getPublicId()->toString(), $path);

        $response = $this->authenticatedRequest($method, $path, $user, [...$change, 'passkey' => $this->passkeyProof($this->stepUpOptions($user), $credential)]);

        $this->assertJsonResponse($response, $status, 'data');
    }

    public function testWithTotpOnAPasskeyThatVerifiedTheUserStandsInForThePasswordAndTheCode(): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);
        $credential = $this->storeCredential($user);

        $response = $this->authenticatedRequest('PUT', '/api/auth/me/password', $user, ['newPassword' => 'changed-password-6', 'passkey' => $this->passkeyProof($this->stepUpOptions($user), $credential)]);

        $this->assertJsonResponse($response, 200, 'data');
        self::assertTrue(password_verify('changed-password-6', $this->storedUser($user)->getPassword() ?? ''));
    }

    public function testAPasskeyThatDidNotVerifyTheUserIsRefused(): void
    {
        $user = $this->createTestUser();
        $credential = $this->storeCredential($user, verifiesUser: false);
        $address = $user->getEmail();

        $response = $this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'passkey' => $this->passkeyProof($this->stepUpOptions($user), $credential)]);

        $this->assertStepUpFailed($response);
        self::assertNull($this->storedUser($user)->getPendingEmail());
        self::assertSame($address, $this->storedUser($user)->getEmail());
    }

    public function testAnotherUsersPasskeyOrChallengeIsRefused(): void
    {
        $user = $this->createTestUser();
        $own = $this->storeCredential($user);
        $other = $this->createTestUser();
        $borrowed = $this->storeCredential($other);

        $borrowedPasskey = $this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'passkey' => $this->passkeyProof($this->stepUpOptions($user), $borrowed)]);
        $borrowedChallenge = $this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'passkey' => $this->passkeyProof($this->stepUpOptions($other), $own)]);

        $this->assertStepUpFailed($borrowedPasskey);
        $this->assertStepUpFailed($borrowedChallenge);
        self::assertNull($this->storedUser($user)->getPendingEmail());
    }

    public function testAPasskeyAssertionConfirmsOneChangeOnly(): void
    {
        $user = $this->createTestUser();
        $credential = $this->storeCredential($user);
        $proof = $this->passkeyProof($this->stepUpOptions($user), $credential);

        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'passkey' => $proof]), 202);

        $this->assertStepUpFailed($this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'passkey' => $proof]));
    }

    public function testTheLimitCountsPasskeyAttempts(): void
    {
        $user = $this->createTestUser();
        $userId = $user->getId()->toString();
        $credential = $this->storeCredential($user);
        $proof = $this->passkeyProof($this->stepUpOptions($user), $credential);
        $proof['challengeKey'] = 'not-a-challenge';
        $this->leaveOneStepUpAttempt($userId);

        $failed = $this->requestFrom('198.51.100.153', 'PUT', '/api/auth/me/email', $userId, ['email' => $this->uniqueEmail(), 'passkey' => $proof]);
        $limited = $this->requestFrom('198.51.100.154', 'PUT', '/api/auth/me/email', $userId, ['email' => $this->uniqueEmail(), 'currentPassword' => self::PASSWORD]);

        $this->assertStepUpFailed($failed);
        $this->assertTooManyRequests($limited);
    }

    public function testThePasswordAndAPasskeyTogetherAreInvalid(): void
    {
        $user = $this->createTestUser();
        $credential = $this->storeCredential($user);
        $proof = $this->passkeyProof($this->stepUpOptions($user), $credential);

        $response = $this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'currentPassword' => self::PASSWORD, 'passkey' => $proof]);

        $error = $this->assertJsonResponse($response, 422, 'error');
        self::assertArrayHasKey('currentPassword', $error['error']['details'] ?? []);
        self::assertNull($this->storedUser($user)->getPendingEmail());
    }

    /**
     * The proofs are checked before any step-up: neither refusal spends the assertion, which then
     * confirms the change on its own. TOTP setup takes no code, so a code beside a passkey is not
     * a second proof there.
     *
     * @param array<string, mixed> $change
     */
    #[DataProvider('passkeyStepUpRoutes')]
    public function testEveryStepUpRouteTakesOneProofOnly(string $method, string $path, array $change, int $status): void
    {
        $user = $this->createTestUser();
        if ($path === '/api/auth/totp/disable') {
            $this->enrolTotp($user);
        }
        $credential = $this->storeCredential($user);
        $path = str_replace('{passkey}', $this->storePasskey($user)->getPublicId()->toString(), $path);
        $proof = $this->passkeyProof($this->stepUpOptions($user), $credential);

        $withPassword = $this->authenticatedRequest($method, $path, $user, [...$change, 'currentPassword' => self::PASSWORD, 'passkey' => $proof]);
        self::assertArrayHasKey('currentPassword', $this->assertJsonResponse($withPassword, 422, 'error')['error']['details'] ?? []);
        if ($path !== '/api/auth/totp/setup') {
            $withCode = $this->authenticatedRequest($method, $path, $user, [...$change, 'totpCode' => '123456', 'passkey' => $proof]);
            self::assertArrayHasKey('totpCode', $this->assertJsonResponse($withCode, 422, 'error')['error']['details'] ?? []);
        }

        $this->assertJsonResponse($this->authenticatedRequest($method, $path, $user, [...$change, 'passkey' => $proof]), $status, 'data');
    }

    /**
     * Turning TOTP off takes neither the password nor the code as required, so that a missing
     * one gets the answer of a wrong one; every other route asks for the password.
     *
     * @param array<string, mixed> $change
     */
    #[DataProvider('stepUpChanges')]
    public function testARequestWithNeitherProofIsRefused(string $method, string $path, array $change): void
    {
        $user = $this->createTestUser();
        $this->enrolTotp($user);
        $path = str_replace('{passkey}', $this->storePasskey($user)->getPublicId()->toString(), $path);

        $response = $this->authenticatedRequest($method, $path, $user, $change);

        if ($path === '/api/auth/totp/disable') {
            $this->assertStepUpFailed($response);
        } else {
            self::assertArrayHasKey('currentPassword', $this->assertJsonResponse($response, 422, 'error')['error']['details'] ?? []);
        }
        self::assertTrue($this->storedUser($user)->hasTotp());
    }

    /** The challenge is spent before the assertion is checked, so a refused one cannot be tried again. */
    public function testARefusedAssertionSpendsItsChallenge(): void
    {
        $user = $this->createTestUser();
        $credential = $this->storeCredential($user);
        $options = $this->stepUpOptions($user);
        $forged = $this->passkeyProof($options, $credential);
        $signature = random_bytes(64) |> base64_encode(...);
        $forged['response']['response']['signature'] = rtrim(strtr($signature, '+/', '-_'), '=');

        $this->assertStepUpFailed($this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'passkey' => $forged]));
        $this->assertStepUpFailed($this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'passkey' => $this->passkeyProof($options, $credential)]));

        self::assertNull($this->storedUser($user)->getPendingEmail());
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'passkey' => $this->passkeyProof($this->stepUpOptions($user), $credential)]), 202);
    }

    public function testAChallengeStoreOutageAnswers503WithRetryAfterAndChangesNothing(): void
    {
        // Replaced before the first request builds the passkey services; the store fails before
        // the assertion is read, so the proof needs no real challenge.
        $user = $this->createTestUser();
        $proof = ['challengeKey' => 'step-up-challenge', 'response' => ['id' => 'AQID', 'rawId' => 'AQID', 'type' => 'public-key', 'response' => []]];
        static::getContainer()->set(PasskeyChallengeStoreInterface::class, new class implements PasskeyChallengeStoreInterface {
            public function put(string $ceremony, string $challengeKey, string $options, int $ttlSeconds): void
            {
                throw new PasskeyChallengeUnavailableException('Connection refused');
            }

            public function take(string $ceremony, string $challengeKey): ?string
            {
                throw new PasskeyChallengeUnavailableException('Connection refused');
            }
        });

        $response = $this->authenticatedRequest('PUT', '/api/auth/me/email', $user, ['email' => $this->uniqueEmail(), 'passkey' => $proof]);

        $this->assertJsonResponse($response, 503, 'error');
        self::assertSame((string) PasskeyChallengeUnavailableException::RETRY_AFTER_SECONDS, $response->headers->get('Retry-After'));
        self::assertNull($this->storedUser($user)->getPendingEmail());
    }

    /**
     * An account without a password signs in only with its passkeys, so it keeps the last one.
     * The refusal comes before step-up: the assertion it was sent stays unspent.
     */
    public function testAnAccountWithoutAPasswordKeepsItsOnlyPasskey(): void
    {
        $guest = User::createGuest('Passkey guest', null);
        $this->userRepository->save($guest);
        $credential = $this->storeCredential($guest);
        $passkey = $this->onlyPasskeyOf($guest);
        $epoch = $this->storedUser($guest)->getCredentialEpoch();
        $proof = $this->passkeyProof($this->stepUpOptions($guest), $credential);

        $response = $this->authenticatedRequest('DELETE', '/api/auth/passkey/' . $passkey->getPublicId()->toString(), $guest, ['passkey' => $proof]);

        $error = $this->assertJsonResponse($response, 409, 'error');
        self::assertSame('last_sign_in_method', $error['error']['details']['reason'] ?? null, (string) $response->getContent());
        self::assertSame('This passkey is the only way to sign in to this account. Add another passkey or set a password first.', $error['error']['message']);
        self::assertNotNull($this->passkeys()->ofId($passkey->getId()), 'The passkey stays.');
        self::assertSame($epoch, $this->storedUser($guest)->getCredentialEpoch(), 'No session was ended.');
        self::assertSame([], $this->recordedEvents($guest, 'user.passkey_deleted'));
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/auth/me/email', $guest, ['email' => $this->uniqueEmail(), 'passkey' => $proof]), 202);
    }

    public function testAnAccountWithoutAPasswordRemovesOneOfTwoPasskeys(): void
    {
        $guest = User::createGuest('Passkey guest', null);
        $this->userRepository->save($guest);
        $credential = $this->storeCredential($guest);
        $kept = $this->onlyPasskeyOf($guest);
        $spare = $this->storePasskey($guest);

        $response = $this->authenticatedRequest('DELETE', '/api/auth/passkey/' . $spare->getPublicId()->toString(), $guest, ['passkey' => $this->passkeyProof($this->stepUpOptions($guest), $credential)]);

        $this->assertJsonResponse($response, 200, 'data');
        $this->entityManager->clear();
        self::assertNull($this->passkeys()->ofId($spare->getId()));
        self::assertNotNull($this->passkeys()->ofId($kept->getId()));
    }

    public function testAnAccountWithAPasswordRemovesItsOnlyPasskeyWithThatPasskey(): void
    {
        $user = $this->createTestUser();
        $credential = $this->storeCredential($user);
        $passkey = $this->onlyPasskeyOf($user);

        $response = $this->authenticatedRequest('DELETE', '/api/auth/passkey/' . $passkey->getPublicId()->toString(), $user, ['passkey' => $this->passkeyProof($this->stepUpOptions($user), $credential)]);

        $this->assertJsonResponse($response, 200, 'data');
        $this->entityManager->clear();
        self::assertNull($this->passkeys()->ofId($passkey->getId()));
    }

    public function testStepUpOptionsNeedAPasskey(): void
    {
        $user = $this->createTestUser();

        $error = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/auth/passkey/step-up/options', $user), 409, 'error');

        self::assertSame('no_passkey', $error['error']['details']['reason'] ?? null);
    }

    private function leaveOneStepUpAttempt(string $userId): void
    {
        $this->trackLimiter('auth_step_up_user', $userId);
        // The test environment sets every limit to 10000.
        self::assertTrue($this->limiter('auth_step_up_user')->create($userId)->consume(9999)->isAccepted());
    }

    private function storedUser(User $user): User
    {
        $this->entityManager->clear();
        $stored = $this->userRepository->findByUuid($user->getId());
        self::assertNotNull($stored);

        return $stored;
    }

    private function storePasskey(User $user): Passkey
    {
        $passkey = Passkey::create(Uuid::generate(), 'Laptop', 'credential-' . bin2hex(random_bytes(8)), ['userHandle' => $user->getPublicId()->toString()], 0);
        $this->passkeys()->save($passkey, $user->getId());

        return $passkey;
    }

    private function storeCredential(User $user, bool $verifiesUser = true): WebAuthnTestCredential
    {
        $credential = new WebAuthnTestCredential($user->getPublicId()->toString(), $this->relyingPartyId(), verifiesUser: $verifiesUser);
        $this->passkeys()->save($credential->passkey(), $user->getId());

        return $credential;
    }

    private function onlyPasskeyOf(User $user): Passkey
    {
        $passkeys = $this->passkeys()->forUser($user->getId());
        self::assertCount(1, $passkeys);

        return $passkeys[0];
    }

    private function relyingPartyId(): string
    {
        $response = $this->requestFrom('198.51.100.155', 'POST', '/api/auth/passkey/authenticate/options', content: []);

        return $this->assertJsonResponse($response, 200, 'data')['data']['options']['rpId'];
    }

    /** @return array{challengeKey: string, options: array<string, mixed>} */
    private function stepUpOptions(User $user): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/auth/passkey/step-up/options', $user), 200, 'data')['data'];
    }

    /**
     * @param array{challengeKey: string, options: array<string, mixed>} $options
     *
     * @return array{challengeKey: string, response: array<string, mixed>}
     */
    private function passkeyProof(array $options, WebAuthnTestCredential $credential): array
    {
        return [
            'challengeKey' => $options['challengeKey'],
            'response' => $credential->assert($options['options']['challenge'], 'https://' . $options['options']['rpId']),
        ];
    }

    private function passkeys(): PasskeyRepositoryInterface
    {
        $passkeys = static::getContainer()->get(PasskeyRepositoryInterface::class);
        self::assertInstanceOf(PasskeyRepositoryInterface::class, $passkeys);

        return $passkeys;
    }

    /** @return list<string> the names of the user's recorded events called $name */
    private function recordedEvents(User $user, string $name): array
    {
        /** @var list<string> */
        return $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT event_name FROM domain_event_outbox WHERE event_name = :name AND payload->>'user_id' = :user",
            ['name' => $name, 'user' => $user->getId()->toString()],
        );
    }

    private function assertStepUpFailed(Response $response): void
    {
        $error = $this->assertJsonResponse($response, 422, 'error');
        self::assertSame('step_up_failed', $error['error']['details']['reason'] ?? null, (string) $response->getContent());
        self::assertSame('The password or code is incorrect.', $error['error']['message']);
    }

    private function uniqueEmail(): string
    {
        return 'step-up-' . bin2hex(random_bytes(4)) . '@baander.app';
    }
}
