<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security;

use App\Auth\Application\Exception\DpopStoreUnavailableException;
use App\Auth\Application\Exception\PasskeyChallengeUnavailableException;
use App\Auth\Application\Port\DpopJtiCacheInterface;
use App\Auth\Application\Port\PasswordHasherInterface;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\LoginBlockRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Auth\Infrastructure\Security\OAuth\DpopNonceManager;
use App\Auth\Infrastructure\Security\OAuth\DpopProofValidator;
use App\Auth\Infrastructure\Security\OAuth\DpopTokenRequestVerifier;
use App\Auth\Infrastructure\Security\Passkey\PasskeyAuthenticator;
use App\Auth\Infrastructure\Security\Totp\TotpService;
use App\Auth\Infrastructure\Security\User\PasswordAuthenticator;
use App\Shared\Application\Http\PublicOrigins;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\Platform\LockWaitExceeded;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Tests\Fixtures\Auth\AuthenticationFailureMessages;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use PHPUnit\Framework\TestCase;
use Doctrine\DBAL\Driver\AbstractException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class PasskeyAuthenticatorTest extends TestCase
{
    private PasskeyAuthenticator $authenticator;

    protected function setUp(): void
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $logger = $this->createStub(LoggerInterface::class);
        $redis = $this->createStub(RedisClientFactory::class);
        $redis->method('borrow')->willReturn(true);
        $verifier = new DpopTokenRequestVerifier(new DpopProofValidator($this->createStub(DpopJtiCacheInterface::class), new PublicOrigins('https://baander.app')), new DpopNonceManager($redis));
        $this->authenticator = new PasskeyAuthenticator($bus, $this->createStub(UserRepositoryInterface::class), $logger, new JsonEncoder(), $verifier, AuthenticationFailureMessages::create());
    }

    public function testSupportsCorrectRoute(): void
    {
        $request = Request::create('/api/auth/login/passkey', 'POST');

        $this->assertTrue($this->authenticator->supports($request));
    }

    public function testDoesNotSupportWrongPath(): void
    {
        $request = Request::create('/api/auth/login', 'POST');

        $this->assertFalse($this->authenticator->supports($request));
    }

    public function testAuthenticateThrowsOnMissingFields(): void
    {
        $request = Request::create('https://baander.app/api/auth/login/passkey', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
        $request->headers->set('DPoP', (new SignedDpopProof())->createWithNonce('POST', 'https://baander.app/api/auth/login/passkey', 'issued-nonce'));

        $this->expectException(BadCredentialsException::class);
        $this->expectExceptionMessage('Invalid credentials.');

        $this->authenticator->authenticate($request);
    }

    /** The nonce store not answering is not a credential failure; the login is told to wait before the ceremony runs. */
    public function testAStoreOutageIsAnsweredWith503BeforeTheCeremony(): void
    {
        $redis = $this->createStub(RedisClientFactory::class);
        $redis->method('borrow')->willThrowException(new \RedisException('Connection refused'));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        $verifier = new DpopTokenRequestVerifier(new DpopProofValidator($this->createStub(DpopJtiCacheInterface::class), new PublicOrigins('https://baander.app')), new DpopNonceManager($redis));
        $authenticator = new PasskeyAuthenticator($bus, $this->createStub(UserRepositoryInterface::class), $this->createStub(LoggerInterface::class), new JsonEncoder(), $verifier, AuthenticationFailureMessages::create());
        $request = Request::create('https://baander.app/api/auth/login/passkey', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"challengeKey":"key","response":{}}');
        $request->headers->set('DPoP', (new SignedDpopProof())->createWithNonce('POST', 'https://baander.app/api/auth/login/passkey', 'issued-nonce'));

        try {
            $authenticator->authenticate($request);
            self::fail('The outage must not be reported as an authentication failure.');
        } catch (ServiceUnavailableHttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            $headers = array_map(strval(...), $exception->getHeaders());
            self::assertEqualsCanonicalizing(['retry-after' => '5', 'cache-control' => 'no-store'], array_change_key_case($headers, CASE_LOWER));
            self::assertInstanceOf(DpopStoreUnavailableException::class, $exception->getPrevious());
        }
    }

    /** The challenge store not answering is not a failed ceremony either. */
    public function testAChallengeStoreOutageIsAnsweredWith503(): void
    {
        $redis = $this->createStub(RedisClientFactory::class);
        $redis->method('borrow')->willReturn(true);
        $outage = new PasskeyChallengeUnavailableException('Passkey challenge storage is unavailable.');
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $command): never => throw new HandlerFailedException(new Envelope($command), [$outage]));
        $verifier = new DpopTokenRequestVerifier(new DpopProofValidator($this->createStub(DpopJtiCacheInterface::class), new PublicOrigins('https://baander.app')), new DpopNonceManager($redis));
        $authenticator = new PasskeyAuthenticator($bus, $this->createStub(UserRepositoryInterface::class), $this->createStub(LoggerInterface::class), new JsonEncoder(), $verifier, AuthenticationFailureMessages::create());
        $request = Request::create('https://baander.app/api/auth/login/passkey', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"challengeKey":"key","response":{}}');
        $request->headers->set('DPoP', (new SignedDpopProof())->createWithNonce('POST', 'https://baander.app/api/auth/login/passkey', 'issued-nonce'));

        try {
            $authenticator->authenticate($request);
            self::fail('The outage must not be reported as an authentication failure.');
        } catch (ServiceUnavailableHttpException $exception) {
            $headers = array_map(strval(...), $exception->getHeaders());
            self::assertEqualsCanonicalizing(['retry-after' => '1', 'cache-control' => 'no-store'], array_change_key_case($headers, CASE_LOWER));
            self::assertSame($outage, $exception->getPrevious());
        }
    }

    /** Neither is a lock that the sign-in waited for in vain: it says nothing about the passkey. */
    public function testADatabaseLimitIsPassedOnInsteadOfRefusingTheCredential(): void
    {
        $redis = $this->createStub(RedisClientFactory::class);
        $redis->method('borrow')->willReturn(true);
        $fault = new LockWaitExceeded(new class ('SQLSTATE[55P03]: Lock not available', '55P03') extends AbstractException {}, null);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $command): never => throw new HandlerFailedException(new Envelope($command), [$fault]));
        $verifier = new DpopTokenRequestVerifier(new DpopProofValidator($this->createStub(DpopJtiCacheInterface::class), new PublicOrigins('https://baander.app')), new DpopNonceManager($redis));
        $authenticator = new PasskeyAuthenticator($bus, $this->createStub(UserRepositoryInterface::class), $this->createStub(LoggerInterface::class), new JsonEncoder(), $verifier, AuthenticationFailureMessages::create());
        $request = Request::create('https://baander.app/api/auth/login/passkey', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"challengeKey":"key","response":{}}');
        $request->headers->set('DPoP', (new SignedDpopProof())->createWithNonce('POST', 'https://baander.app/api/auth/login/passkey', 'issued-nonce'));

        $this->expectExceptionObject($fault);

        $authenticator->authenticate($request);
    }

    public function testOnAuthenticationSuccessReturnsNull(): void
    {
        $result = $this->authenticator->onAuthenticationSuccess(
            Request::create('/'),
            $this->createStub(TokenInterface::class),
            'main',
        );

        $this->assertNull($result);
    }

    public function testOnAuthenticationFailureReturnsStructuredError(): void
    {
        $result = $this->authenticator->onAuthenticationFailure(
            Request::create('/'),
            new BadCredentialsException('Invalid credentials.'),
        );

        $this->assertInstanceOf(JsonResponse::class, $result);
        $this->assertSame(401, $result->getStatusCode());

        $data = json_decode((string) $result->getContent(), true);
        $this->assertArrayHasKey('error', $data);
        $this->assertArrayHasKey('message', $data['error']);
        $this->assertArrayHasKey('code', $data['error']);
        $this->assertSame('AUTH_INVALID_CREDENTIALS', $data['error']['code']);
        $this->assertSame('Invalid credentials.', $data['error']['message']);
    }
}
