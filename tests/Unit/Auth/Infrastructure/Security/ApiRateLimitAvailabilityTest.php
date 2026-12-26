<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security;

use App\Auth\Application\Exception\PasskeyChallengeUnavailableException;
use App\Auth\Infrastructure\Security\ApiRateLimitListener;
use Baander\RedisRateLimiter\Exception\RateLimiterUnavailableException;
use App\Shared\Infrastructure\EventListener\ExceptionSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Translation\Translator;

final class ApiRateLimitAvailabilityTest extends TestCase
{
    /** @return iterable<string, array{string, bool, \Throwable|null}> the route, whether signed in, and what ended the request in the firewall */
    public static function deniedRequests(): iterable
    {
        yield 'anonymous' => ['api_example', false, null];
        yield 'authenticated' => ['api_example', true, null];
        yield 'firewall denial' => ['api_example', false, new AccessDeniedException()];
        yield 'server fault during a sign-in' => ['api_example', false, new PasskeyChallengeUnavailableException('Passkey challenge storage is unavailable.')];
        yield 'similarly named route' => ['auth_logout_other', true, null];
    }

    #[DataProvider('deniedRequests')]
    public function testUnavailableBudgetStopsTheController(string $route, bool $authenticated, ?\Throwable $firewallFailure): void
    {
        [$response, $calls] = $this->request($route, $authenticated, $firewallFailure);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('1', $response->headers->get('Retry-After'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame(0, $calls);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function revocationRoutes(): iterable
    {
        foreach (['auth_logout', 'oauth_revoke'] as $route) {
            yield $route . ' anonymous' => [$route, false];
            yield $route . ' authenticated' => [$route, true];
        }
    }

    #[DataProvider('revocationRoutes')]
    public function testUnavailableGenericBudgetAllowsRevocation(string $route, bool $authenticated): void
    {
        [$response, $calls] = $this->request($route, $authenticated, null);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(1, $calls);
    }

    #[DataProvider('revocationRoutes')]
    public function testExhaustedGenericBudgetStillRejectsRevocation(string $route, bool $authenticated): void
    {
        [$response, $calls] = $this->request($route, $authenticated, null, true);

        self::assertSame(429, $response->getStatusCode());
        self::assertMatchesRegularExpression('/^[1-9]\d*$/', (string) $response->headers->get('Retry-After'));
        self::assertSame(0, $calls);
    }

    /** @return array{Response, int} */
    private function request(string $route, bool $authenticated, ?\Throwable $firewallFailure, bool $exhausted = false): array
    {
        $factory = $this->createMock(RateLimiterFactoryInterface::class);
        if ($exhausted) {
            $limiter = $this->createMock(LimiterInterface::class);
            $limiter->expects(self::once())->method('consume')->with(1)
                ->willReturn(new RateLimit(0, new \DateTimeImmutable('+30 seconds'), false, 1));
            $factory->expects(self::once())->method('create')->willReturn($limiter);
        } else {
            $factory->expects(self::once())->method('create')->willThrowException(new RateLimiterUnavailableException());
        }
        $storage = new TokenStorage();
        if ($authenticated) {
            $storage->setToken(new UsernamePasswordToken(new InMemoryUser('user@baander.app', null), 'test', ['ROLE_USER']));
        }
        $listener = new ApiRateLimitListener($factory, $factory, $storage, new NullLogger(), 'test');
        $events = new EventDispatcher();
        if ($firewallFailure !== null) {
            $events->addListener(KernelEvents::REQUEST, static fn (): never => throw $firewallFailure, 8);
        }
        $events->addListener(KernelEvents::REQUEST, $listener->onKernelRequest(...), 7);
        $events->addListener(KernelEvents::EXCEPTION, $listener->onException(...), 2);
        $events->addListener(KernelEvents::EXCEPTION, new ExceptionSubscriber(new NullLogger(), new Translator('en')));
        $calls = 0;
        $request = Request::create('/api/example', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
        $request->attributes->set('_route', $route);
        $request->attributes->set('_controller', static function () use (&$calls): Response {
            ++$calls;

            return new Response(status: 204);
        });
        $response = (new HttpKernel($events, new ControllerResolver(), new RequestStack(), new ArgumentResolver()))->handle($request);

        return [$response, $calls];
    }
}
