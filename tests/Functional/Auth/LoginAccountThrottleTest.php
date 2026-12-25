<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Application\Port\SubsonicCredentialAdministrationInterface;
use App\Auth\Domain\Model\AppKeySecret;
use App\Tests\Fixtures\Auth\FirstPartyOAuthClient;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use Symfony\Component\HttpFoundation\Response;

/**
 * Failed password logins are limited per account across client addresses. The test
 * environment raises every limit to 10000, so each test spends the bucket down to the
 * failures it then makes over HTTP.
 */
final class LoginAccountThrottleTest extends RateLimitTestCase
{
    private const string URI = 'http://localhost/api/auth/login';
    private const string LIMITER = 'auth_login_email_failures';
    private const string SUBSONIC_LIMITER = 'auth_subsonic_failures';

    public function testFailuresFromTwentyAddressesLockTheAccountForEveryAddress(): void
    {
        $user = $this->createTestUser(password: 'right-password-1');
        $this->spendAllBut(20, $user->getEmail());

        foreach (range(1, 20) as $host) {
            $failed = $this->login('198.18.10.' . $host, $user->getEmail(), 'wrong-password-' . $host);
            self::assertSame(401, $failed->getStatusCode(), (string) $failed->getContent());
        }

        // A new address with the right password, and a case variant of the address, wait too.
        $this->assertTooManyRequests($this->login('198.18.10.21', $user->getEmail(), 'right-password-1'));
        $upperCaseEmail = strtoupper($user->getEmail());
        $this->assertTooManyRequests($this->login('198.18.10.22', $upperCaseEmail, 'right-password-1'));
    }

    public function testASuccessfulLoginIsNotCharged(): void
    {
        FirstPartyOAuthClient::entity(static::getContainer(), $this->entityManager);
        $user = $this->createTestUser(password: 'right-password-1');
        $this->spendAllBut(1, $user->getEmail());

        $success = $this->login('198.18.10.30', $user->getEmail(), 'right-password-1');
        self::assertSame(200, $success->getStatusCode(), (string) $success->getContent());

        $last = $this->login('198.18.10.31', $user->getEmail(), 'wrong-password');
        self::assertSame(401, $last->getStatusCode(), (string) $last->getContent());
        $this->assertTooManyRequests($this->login('198.18.10.32', $user->getEmail(), 'right-password-1'));
    }

    public function testAnUnknownAddressIsLimitedLikeAKnownOne(): void
    {
        $known = $this->createTestUser()->getEmail();
        $unknown = 'nobody-' . bin2hex(random_bytes(4)) . '@baander.app';
        $this->spendAllBut(1, $known);
        $this->spendAllBut(1, $unknown);

        $knownFailure = $this->login('198.18.10.40', $known, 'wrong-password');
        $unknownFailure = $this->login('198.18.10.40', $unknown, 'wrong-password');
        self::assertSame(401, $unknownFailure->getStatusCode(), (string) $unknownFailure->getContent());
        self::assertSame($knownFailure->getContent(), $unknownFailure->getContent());

        $knownLimited = $this->login('198.18.10.41', $known, 'wrong-password');
        $unknownLimited = $this->login('198.18.10.41', $unknown, 'wrong-password');
        $this->assertTooManyRequests($unknownLimited);
        self::assertSame($knownLimited->getStatusCode(), $unknownLimited->getStatusCode());
        self::assertSame($knownLimited->getContent(), $unknownLimited->getContent());
    }

    public function testAnAppWithADeadKeyLeavesTheSignInOfItsMemberAlone(): void
    {
        FirstPartyOAuthClient::entity(static::getContainer(), $this->entityManager);
        $email = $this->createTestUser(password: 'right-password-1')->getEmail();
        static::getContainer()->get(SubsonicCredentialAdministrationInterface::class)->setPassword($email, 'subsonic-password-1');
        $this->spendAllBut(1, $email);
        $this->spendAllBut(2, $email, self::SUBSONIC_LIMITER);
        $deadKey = AppKeySecret::generate()->toString();
        $token = ['s' => 'c19b2d', 't' => md5($deadKey . 'c19b2d')];

        foreach ([['p' => $deadKey], ['p' => ucfirst($deadKey)], $token, $token] as $signIn) {
            $this->assertRefusedBySubsonicApi('198.18.10.50', ['u' => $email, ...$signIn]);
        }
        self::assertFalse($this->limiter(self::SUBSONIC_LIMITER)->create($email)->consume()->isAccepted());
        $login = $this->login('198.18.10.51', $email, 'right-password-1');
        self::assertSame(200, $login->getStatusCode(), (string) $login->getContent());

        $this->assertRefusedBySubsonicApi('198.18.10.50', ['u' => $email, 'p' => 'wrong-password']);
        $this->assertTooManyRequests($this->login('198.18.10.51', $email, 'right-password-1'));
    }

    public function testRefusedAccountPasswordsOfTheSubsonicApiAreLimitedPerClientAddress(): void
    {
        $email = $this->createTestUser(password: 'right-password-1')->getEmail();
        $this->spendAllBut(1, '198.18.10.60', 'auth_subsonic_failures_ip');
        $this->trackLimiter(self::LIMITER, 'nobody@baander.app');

        $this->assertRefusedBySubsonicApi('198.18.10.60', ['u' => 'nobody@baander.app', 'p' => 'guess-1']);
        $this->assertRefusedBySubsonicApi('198.18.10.60', ['u' => $email, 'p' => 'right-password-1']);
        $elsewhere = $this->subsonicPing('198.18.10.61', ['u' => $email, 'p' => 'right-password-1']);
        self::assertStringContainsString('"status":"ok"', $elsewhere);
    }

    private function spendAllBut(int $remaining, string $key, string $limiter = self::LIMITER): void
    {
        $this->trackLimiter($limiter, $key);
        self::assertTrue($this->limiter($limiter)->create($key)->consume(10000 - $remaining)->isAccepted());
    }

    /** @param array<string, string> $signIn */
    private function assertRefusedBySubsonicApi(string $ip, array $signIn): void
    {
        self::assertStringContainsString('"code":40', $this->subsonicPing($ip, $signIn));
    }

    /** @param array<string, string> $signIn */
    private function subsonicPing(string $ip, array $signIn): string
    {
        $this->client->request('GET', '/rest/ping', ['f' => 'json', ...$signIn], server: ['REMOTE_ADDR' => $ip]);

        return (string) $this->client->getResponse()->getContent();
    }

    private function login(string $ip, string $email, string $password): Response
    {
        $key = new SignedDpopProof();
        $challenge = $this->post($ip, $email, $password, $key->create('POST', self::URI, 'no-access-token'));
        $nonce = $challenge->headers->get('DPoP-Nonce');
        self::assertIsString($nonce, (string) $challenge->getContent());

        return $this->post($ip, $email, $password, $key->createWithNonce('POST', self::URI, $nonce));
    }

    private function post(string $ip, string $email, string $password, string $proof): Response
    {
        $this->client->request('POST', '/api/auth/login', [], [], [
            'REMOTE_ADDR' => $ip,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_DPOP' => $proof,
        ], json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR));

        return $this->client->getResponse();
    }
}
