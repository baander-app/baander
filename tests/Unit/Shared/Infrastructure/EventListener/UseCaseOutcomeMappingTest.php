<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\EventListener;

use App\Auth\Application\Exception\PasskeyChallengeUnavailableException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use Baander\RedisRateLimiter\Exception\RateLimiterUnavailableException;
use App\Shared\Application\Exception\RetryableFault;
use App\Shared\Infrastructure\Doctrine\Platform\CommittedWork;
use App\Shared\Infrastructure\Doctrine\Platform\ConnectionWaitExceeded;
use App\Shared\Infrastructure\Doctrine\Platform\LockWaitExceeded;
use App\Shared\Infrastructure\Doctrine\Platform\QueryTimeExceeded;
use App\Shared\Application\Exception\ServiceUnavailableException;
use App\Shared\Application\Http\RequestLocale;
use App\Shared\Application\Http\WritesByGet;
use App\Shared\Infrastructure\EventListener\ExceptionSubscriber;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Swoole\Coroutine;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolverInterface;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use stdClass;
use Throwable;

/** The shared use case outcomes reach the HTTP client as 404, 409 and 422 with the shared error envelope. */
final class UseCaseOutcomeMappingTest extends TestCase
{
    private Translator $translator;

    protected function setUp(): void
    {
        $this->translator = new Translator('en');
        $this->translator->addLoader('array', new ArrayLoader());
        $this->translator->addResource('array', ['errors.slug_exists' => 'Et bibliotek med slug "{slug}" findes allerede.'], 'da', 'library+intl-icu');
    }

    /** @return iterable<string, array{Throwable, int}> */
    public static function outcomes(): iterable
    {
        yield 'not found' => [new NotFoundException('No library has the ID "music".'), Response::HTTP_NOT_FOUND];
        yield 'conflict' => [new ConflictException('A scan of "Music" is already running.'), Response::HTTP_CONFLICT];
        yield 'invalid input' => [new InvalidInputException('The cron expression "* *" is not valid.'), Response::HTTP_UNPROCESSABLE_ENTITY];
        yield 'service unavailable' => [new ServiceUnavailableException('LRCLIB is not reachable; try again later.'), Response::HTTP_SERVICE_UNAVAILABLE];
    }

    #[DataProvider('outcomes')]
    public function testAnOutcomeThrownByAControllerGetsItsStatusAndTheSharedErrorEnvelope(Throwable $outcome, int $status): void
    {
        $response = $this->handle(static function () use ($outcome): never {
            throw $outcome;
        });

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(['error' => ['message' => $outcome->getMessage(), 'code' => $status]], $this->body($response));
    }

    public function testAConflictFromAHandlerBehindTheBusIsA409NotA500(): void
    {
        $bus = $this->bus(static function (): never {
            throw new ConflictException('A scan of "Music" is already running.', ['reason' => 'scan_running']);
        });

        $response = $this->handle($this->dispatching($bus));

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(
            ['error' => ['message' => 'A scan of "Music" is already running.', 'code' => 409, 'details' => ['reason' => 'scan_running']]],
            $this->body($response),
        );
    }

    /** @return iterable<string, array{PartyRefusal, string}> every party refusal and the code clients read */
    public static function partyRefusals(): iterable
    {
        yield 'the party has ended' => [PartyRefusal::Ended, 'party_ended'];
        yield 'the party is full' => [PartyRefusal::Full, 'party_full'];
        yield 'the host declined' => [PartyRefusal::Declined, 'party_join_declined'];
        yield 'the host removed the user' => [PartyRefusal::RemovedByHost, 'party_removed_by_host'];
        yield 'an administrator removed the user' => [PartyRefusal::RemovedByAdministrator, 'party_removed_by_administrator'];
        yield 'parties are switched off' => [PartyRefusal::SwitchedOff, 'parties_switched_off'];
        yield 'as many parties as allowed are running' => [PartyRefusal::ConcurrentLimit, 'party_concurrent_limit'];
        yield 'no stream is free' => [PartyRefusal::NoStreamFree, 'party_no_stream_free'];
        yield 'the user may not host' => [PartyRefusal::MayNotHost, 'party_may_not_host'];
        yield 'the queue is full' => [PartyRefusal::QueueFull, 'party_queue_full'];
        yield 'the user takes part in another party' => [PartyRefusal::InAnotherParty, 'party_in_another_party'];
        yield 'the user holds no invitation' => [PartyRefusal::NotInvited, 'party_not_invited'];
        yield 'an administrator removed the invitee' => [PartyRefusal::InviteeRemovedByAdministrator, 'party_invitee_removed_by_administrator'];
        yield 'a party runs in the room' => [PartyRefusal::RoomBusy, 'party_room_busy'];
        yield 'the party holds as many invitations as it may' => [PartyRefusal::InvitationsFull, 'party_invitations_full'];
        yield 'the invited user has joined' => [PartyRefusal::InviteeJoined, 'party_invitee_joined'];
    }

    public function testEveryPartyRefusalHasACaseInTheHttpMappingTests(): void
    {
        $this->assertSame(
            array_map(static fn (PartyRefusal $refusal): string => $refusal->value, PartyRefusal::cases()),
            array_column(iterator_to_array(self::partyRefusals(), false), 1),
        );
    }

    #[DataProvider('partyRefusals')]
    public function testAPartyRefusalFromAHandlerIsA409WhoseBodyCarriesItsCode(PartyRefusal $refusal, string $code): void
    {
        $refused = new PartyRefusedException($refusal);

        $response = $this->handle($this->dispatching($this->bus(static function () use ($refused): never {
            throw $refused;
        })), path: '/api/party/sessions/');

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(
            ['error' => ['message' => $refused->getMessage(), 'code' => 409, 'details' => ['reason' => $code]]],
            $this->body($response),
        );
    }

    public function testAnOutcomeFromANestedDispatchIsUnwrappedThroughEveryHandlerFailure(): void
    {
        $inner = $this->bus(static function (): never {
            throw new NotFoundException('No library has the ID "music".');
        });
        $outer = $this->bus(static fn (): mixed => $inner->dispatch(new stdClass()));

        $response = $this->handle($this->dispatching($outer));

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertSame(['error' => ['message' => 'No library has the ID "music".', 'code' => 404]], $this->body($response));
    }

    public function testATranslatableOutcomeFromAHandlerIsReportedInTheRequestsLanguage(): void
    {
        $bus = $this->bus(static function (): never {
            throw new class ('A library with the slug "jazz" already exists.', ['reason' => 'slug_exists']) extends ConflictException implements TranslatableInterface {
                public function trans(TranslatorInterface $translator, ?string $locale = null): string
                {
                    return $translator->trans('errors.slug_exists', ['slug' => 'jazz'], 'library', $locale);
                }
            };
        });

        $response = $this->handle($this->dispatching($bus), 'da');

        $this->assertSame('en', $this->translator->getLocale());
        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(
            ['error' => ['message' => 'Et bibliotek med slug "jazz" findes allerede.', 'code' => 409, 'details' => ['reason' => 'slug_exists']]],
            $this->body($response),
        );
    }

    /**
     * A 503 raised with a retry delay keeps its headers, so a token endpoint can answer a
     * server fault by throwing; the body stays the generic envelope.
     */
    public function testA503HttpExceptionKeepsItsRetryAfterAndCacheHeaders(): void
    {
        $response = $this->handle(static function (): never {
            throw new ServiceUnavailableHttpException(5, 'The token store is unavailable.', new \RuntimeException('SQLSTATE[08006] connection terminated'), headers: ['Cache-Control' => 'no-store']);
        });

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        $this->assertSame('5', $response->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(['error' => ['message' => 'An unexpected error occurred.', 'code' => 503]], $this->body($response));
    }

    public function testARateLimiterOutageHasRetryAndNoStoreHeaders(): void
    {
        $response = $this->handle(static function (): never {
            throw new RateLimiterUnavailableException();
        });

        $this->assertRateLimiterUnavailable($response);
    }

    public function testARateLimiterOutageWrappedByMessengerHasRetryAndNoStoreHeaders(): void
    {
        $response = $this->handle($this->dispatching($this->bus(static function (): never {
            throw new RateLimiterUnavailableException();
        })));

        $this->assertRateLimiterUnavailable($response);
    }

    private function assertRateLimiterUnavailable(Response $response): void
    {
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('1', $response->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([
            'error' => ['message' => (new RateLimiterUnavailableException())->getMessage(), 'code' => 503],
        ], $this->body($response));
    }

    /** A store outage behind the bus is a 503 the client retries, not a 500, and its message stays in the log. */
    public function testARetryableFaultFromAHandlerIsA503WithRetryAfterAndNoStore(): void
    {
        $response = $this->handle($this->dispatching($this->bus(static function (): never {
            throw new class ('The client assertion jti store is unavailable.') extends \RuntimeException implements RetryableFault {};
        })));

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        $this->assertSame((string) RetryableFault::RETRY_AFTER_SECONDS, $response->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(
            ['error' => ['message' => 'The server is temporarily unavailable; retry after the Retry-After delay.', 'code' => 503]],
            $this->body($response),
        );
    }

    public function testARetryableFaultWithADelayOfItsOwnAnswersThatDelay(): void
    {
        $response = $this->handle($this->dispatching($this->bus(static function (): never {
            throw new PasskeyChallengeUnavailableException('Passkey challenge storage is unavailable.');
        })));

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        $this->assertSame((string) PasskeyChallengeUnavailableException::RETRY_AFTER_SECONDS, $response->headers->get('Retry-After'));
    }

    /**
     * A transaction whose lock wait passed its lock timeout decided nothing, nor did one that got no
     * server connection, so its handler's failure is a 503 the client retries.
     */
    #[DataProvider('undecidedTransactions')]
    public function testATransactionThatDecidedNothingIsA503WithRetryAfterAndNoStore(DriverException $fault): void
    {
        $response = $this->handle($this->dispatching($this->bus(static fn (): never => throw $fault)));

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        $this->assertSame((string) RetryableFault::RETRY_AFTER_SECONDS, $response->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(
            ['error' => ['message' => 'The server is temporarily unavailable; retry after the Retry-After delay.', 'code' => 503]],
            $this->body($response),
        );
    }

    /** A request can commit one transaction and wait in the next. Sent again, it would repeat the first. */
    #[DataProvider('undecidedTransactions')]
    #[RequiresPhpExtension('swoole')]
    public function testARequestThatHasCommittedAnotherTransactionIsNotToBeRepeated(DriverException $fault): void
    {
        $response = $this->afterACommit($fault, 'POST');

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        $this->assertFalse($response->headers->has('Retry-After'));
        $this->assertSame(['reason' => ExceptionSubscriber::PARTLY_DONE], $this->body($response)['error']['details']);
    }

    /** What a GET of our own API commits is as good when it happens twice. */
    #[DataProvider('undecidedTransactions')]
    #[RequiresPhpExtension('swoole')]
    public function testASafeMethodIsRepeatedWhateverItHasCommitted(DriverException $fault): void
    {
        $response = $this->afterACommit($fault, 'GET');

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        $this->assertSame((string) RetryableFault::RETRY_AFTER_SECONDS, $response->headers->get('Retry-After'));
        $this->assertArrayNotHasKey('details', $this->body($response)['error']);
    }

    #[DataProvider('undecidedTransactions')]
    #[RequiresPhpExtension('swoole')]
    public function testAGetOfARouteThatWritesByGetIsNotToBeRepeatedOnceItHasCommitted(DriverException $fault): void
    {
        $response = $this->afterACommit($fault, 'GET', [WritesByGet::ATTRIBUTE => true]);

        $this->assertFalse($response->headers->has('Retry-After'));
        $this->assertSame(['reason' => ExceptionSubscriber::PARTLY_DONE], $this->body($response)['error']['details']);
    }

    /** @return iterable<string, array{DriverException}> */
    public static function undecidedTransactions(): iterable
    {
        yield 'a lock wait' => [new LockWaitExceeded(new class ('SQLSTATE[55P03]: Lock not available: canceling statement due to lock timeout', '55P03') extends AbstractException {}, null)];
        yield 'a wait for a server connection' => [new ConnectionWaitExceeded(new class ('SQLSTATE[HY000]: General error: 7 FATAL:  query_wait_timeout', 'HY000') extends AbstractException {}, null)];
    }

    /** The same query would run as long again, so the answer asks for no retry and says why. */
    public function testAQueryPastItsTimeLimitIsA503WithItsReasonAndNoRetryAfter(): void
    {
        $response = $this->handle($this->dispatching($this->bus(static function (): never {
            throw new QueryTimeExceeded(new class ('SQLSTATE[57014]: Query canceled: canceling statement due to statement timeout', '57014') extends AbstractException {}, null);
        })));

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        $this->assertFalse($response->headers->has('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(
            ['error' => ['message' => 'The database took too long to answer.', 'code' => 503, 'details' => ['reason' => 'query_time_limit']]],
            $this->body($response),
        );
    }

    public function testAnotherDatabaseErrorFromAHandlerStaysA500(): void
    {
        $response = $this->handle($this->dispatching($this->bus(static function (): never {
            throw new DriverException(new class ('SQLSTATE[42P01]: Undefined table', '42P01') extends AbstractException {}, null);
        })));

        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $this->assertFalse($response->headers->has('Retry-After'));
    }

    /** The status's own message replaces the exception's, which may name internals. */
    public function testAClientErrorHttpExceptionFromAHandlerOnAnApiPathIsTheEnvelopeInTheRequestsLanguage(): void
    {
        $this->translator->addResource('array', ['errors.not_found.resource' => 'Ressource ikke fundet.'], 'da', 'messages+intl-icu');
        $bus = $this->bus(static function (): never {
            throw new NotFoundHttpException('No row in media_files for 0198f0c2-7c4e-7a51-b37e-3f1c2a9d4e10.');
        });

        $response = $this->handle($this->dispatching($bus), 'da');

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertSame(['error' => ['message' => 'Ressource ikke fundet.', 'code' => 404]], $this->body($response));
    }

    public function testAClientErrorHttpExceptionOutsideTheApiIsPassedOnUnwrappedForTheFrameworkToRender(): void
    {
        $bus = $this->bus(static function (): never {
            throw new NotFoundHttpException('No such page.');
        });

        $this->expectException(NotFoundHttpException::class);

        $this->handle($this->dispatching($bus), path: '/library');
    }

    /**
     * The answer to a request that commits one transaction and meets the fault in the next.
     *
     * @param array<string, bool> $attributes
     */
    private function afterACommit(DriverException $fault, string $method, array $attributes = []): Response
    {
        $handler = static function () use ($fault): never {
            CommittedWork::note();
            throw $fault;
        };
        $response = null;
        Coroutine\run(function () use ($handler, $method, $attributes, &$response): void {
            $response = $this->handle($this->dispatching($this->bus($handler)), method: $method, attributes: $attributes);
        });
        $this->assertInstanceOf(Response::class, $response);

        return $response;
    }

    /** @param array<string, bool> $attributes */
    private function handle(callable $controller, ?string $language = null, string $path = '/api/admin/libraries/music/scan', string $method = 'POST', array $attributes = []): Response
    {
        $request = Request::create($path, $method);
        $request->attributes->add($attributes);
        if ($language !== null) {
            $request->attributes->set(RequestLocale::ATTRIBUTE, $language);
        }

        $events = new EventDispatcher();
        $events->addListener(KernelEvents::EXCEPTION, new ExceptionSubscriber(new NullLogger(), $this->translator));
        $controllers = new class ($controller) implements ControllerResolverInterface {
            /** @param callable $controller */
            public function __construct(private $controller)
            {
            }

            public function getController(Request $request): callable
            {
                return $this->controller;
            }
        };
        $arguments = new class implements ArgumentResolverInterface {
            /** @return array<mixed> */
            public function getArguments(Request $request, callable $controller, ?\ReflectionFunctionAbstract $reflector = null): array
            {
                return [];
            }
        };

        return (new HttpKernel($events, $controllers, new RequestStack(), $arguments))
            ->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
    }

    /** A controller that dispatches a message through the bus, as the admin controllers do. */
    private function dispatching(MessageBusInterface $bus): callable
    {
        return static function () use ($bus): Response {
            $bus->dispatch(new stdClass());

            return new Response();
        };
    }

    private function bus(callable $handler): MessageBusInterface
    {
        return new MessageBus([new HandleMessageMiddleware(new HandlersLocator([stdClass::class => [$handler]]))]);
    }

    /** @return array<mixed> */
    private function body(Response $response): array
    {
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);

        return $body;
    }
}
