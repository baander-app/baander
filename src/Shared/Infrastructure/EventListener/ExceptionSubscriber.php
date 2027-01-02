<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\EventListener;

use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\LockWaitFault;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Exception\RefusalReasonInterface;
use App\Shared\Application\Exception\RetryableFault;
use App\Shared\Application\Exception\ServiceUnavailableException;
use App\Shared\Application\Http\RequestLocale;
use App\Shared\Application\Http\WritesByGet;
use App\Shared\Infrastructure\Doctrine\Platform\CommittedWork;
use App\Shared\Infrastructure\Doctrine\Platform\ConnectionWaitExceeded;
use App\Shared\Infrastructure\Doctrine\Platform\QueryTimeExceeded;
use App\Shared\Infrastructure\Http\ApiRequestPath;
use App\Shared\Interface\DTO\ApiError;
use Baander\RedisRateLimiter\Exception\RateLimiterUnavailableException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 0)]
final class ExceptionSubscriber
{
    /** The message of each client error status with wording of its own, in the `messages` catalog. */
    private const array CLIENT_ERROR_MESSAGES = [
        Response::HTTP_BAD_REQUEST => 'errors.bad_request.default',
        Response::HTTP_UNAUTHORIZED => 'errors.unauthorized.default',
        Response::HTTP_FORBIDDEN => 'errors.forbidden.default',
        Response::HTTP_NOT_FOUND => 'errors.not_found.resource',
        Response::HTTP_METHOD_NOT_ALLOWED => 'errors.method_not_allowed.default',
        Response::HTTP_TOO_MANY_REQUESTS => 'errors.too_many_requests.default',
    ];

    private const string CLIENT_ERROR_MESSAGE = 'errors.client_error.default';

    /** Tells the client that sending the same request again would repeat what it has already done. */
    public const string PARTLY_DONE = 'partly_done';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
    )
    {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        // A handler's exception reaches the controller wrapped in HandlerFailedException.
        $exception = HandlerFailure::cause($event->getThrowable());
        if ($exception !== $event->getThrowable()) {
            $event->setThrowable($exception);
        }

        if ($this->respondWithOutcome($event, $exception) || $this->respondToServerFault($event, $exception) || $this->respondToClientError($event, $exception)) {
            return;
        }

        if ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();

            // A client error outside the API is the framework's to render, and is not logged here.
            if ($status < 500) {
                return;
            }

        } else {
            $status = Response::HTTP_INTERNAL_SERVER_ERROR;

        }
        $this->logger->error('{exception_class}: {message}', [
            'exception_class' => $exception::class,
            'message'         => $exception->getMessage(),
            'exception'       => $exception,
        ]);

        $error = new ApiError(
            message: $this->getSafeMessage($exception, $status),
            code: $status,
        );

        // A 503 raised with a retry delay keeps its Retry-After and cache headers, so an
        // endpoint can answer a server fault by throwing; other 5xx carry none.
        $headers = $exception instanceof HttpExceptionInterface && $status === Response::HTTP_SERVICE_UNAVAILABLE
            ? $exception->getHeaders()
            : [];

        $event->setResponse(new JsonResponse(
            $error->toArray(),
            $status,
            $headers,
        ));
    }

    /**
     * The shared use case outcomes: 404, 409 or 422 for client errors, and 503 when an external
     * service did not answer, each with the message and details.
     * An outcome that is also TranslatableInterface is reported in the request's language
     * (RequestLocale); getMessage() stays English for the console and logs.
     */
    private function respondWithOutcome(ExceptionEvent $event, Throwable $exception): bool
    {
        [$status, $details] = match (true) {
            $exception instanceof NotFoundException => [Response::HTTP_NOT_FOUND, $exception->details],
            $exception instanceof ConflictException => [Response::HTTP_CONFLICT, $exception->details],
            $exception instanceof InvalidInputException => [Response::HTTP_UNPROCESSABLE_ENTITY, $exception->details],
            $exception instanceof RateLimiterUnavailableException => [Response::HTTP_SERVICE_UNAVAILABLE, []],
            $exception instanceof ServiceUnavailableException => [Response::HTTP_SERVICE_UNAVAILABLE, $exception->details],
            default => [null, []],
        };
        if ($status === null) {
            return false;
        }

        $message = $exception instanceof TranslatableInterface
            ? $exception->trans($this->translator, $this->locale($event))
            : $exception->getMessage();
        $error = new ApiError($message, $status, $details);
        $headers = $exception instanceof RateLimiterUnavailableException
            ? ['Retry-After' => '1', 'Cache-Control' => 'no-store']
            : [];
        $event->setResponse(new JsonResponse($error->toArray(), $status, $headers));

        return true;
    }

    /**
     * 503 with Retry-After for a fault that decided nothing about the request, so the client
     * retries it with the same credentials: a RetryableFault. A wait for a lock or for a server
     * connection decides nothing about its transaction alone. When the request has committed
     * another one before, the answer is a 503 without Retry-After that names its reason, as for a
     * QueryTimeExceeded. A safe method may be repeated whatever it has committed, except on a route
     * that WritesByGet. The fault is logged; its message is not shown.
     */
    private function respondToServerFault(ExceptionEvent $event, Throwable $exception): bool
    {
        if (!$exception instanceof RetryableFault && !$exception instanceof QueryTimeExceeded) {
            return false;
        }

        $this->logger->error('{exception_class}: {message}', [
            'exception_class' => $exception::class,
            'message'         => $exception->getMessage(),
            'exception'       => $exception,
        ]);
        $waited = $exception instanceof LockWaitFault || $exception instanceof ConnectionWaitExceeded;
        [$error, $headers] = match (true) {
            $waited && self::hasChanged($event->getRequest()) => [
                new ApiError('The request was carried out only in part. Check what it has changed before you repeat it.', Response::HTTP_SERVICE_UNAVAILABLE, ['reason' => self::PARTLY_DONE]),
                [],
            ],
            $exception instanceof RetryableFault => [
                new ApiError('The server is temporarily unavailable; retry after the Retry-After delay.', Response::HTTP_SERVICE_UNAVAILABLE),
                ['Retry-After' => (string) $exception::RETRY_AFTER_SECONDS],
            ],
            default => [
                new ApiError('The database took too long to answer.', Response::HTTP_SERVICE_UNAVAILABLE, ['reason' => QueryTimeExceeded::REASON]),
                [],
            ],
        };
        $event->setResponse(new JsonResponse($error->toArray(), Response::HTTP_SERVICE_UNAVAILABLE, [...$headers, 'Cache-Control' => 'no-store']));

        return true;
    }

    /** Whether the request has committed a change that it would make again when it is repeated. */
    private static function hasChanged(Request $request): bool
    {
        return CommittedWork::exists() && (!$request->isMethodSafe() || $request->attributes->getBoolean(WritesByGet::ATTRIBUTE));
    }

    /**
     * A 4xx HTTP exception as the shared error envelope, with its status's message in the
     * request's language and the exception's headers (Allow, Retry-After). Its own message is
     * not shown; the router's names the unmatched request. A refusal that names its reason
     * for the client passes it on as `details.reason`. A 401 or 403, including the
     * firewall's refusals, answers so on every path, any other client error only on an API
     * path; elsewhere the framework renders it.
     */
    private function respondToClientError(ExceptionEvent $event, Throwable $exception): bool
    {
        if (!$exception instanceof HttpExceptionInterface || $exception->getStatusCode() >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            return false;
        }

        $status = $exception->getStatusCode();
        $refusal = $status === Response::HTTP_UNAUTHORIZED || $status === Response::HTTP_FORBIDDEN;
        if (!$refusal && !ApiRequestPath::isApi($event->getRequest())) {
            return false;
        }

        $key = self::CLIENT_ERROR_MESSAGES[$status] ?? self::CLIENT_ERROR_MESSAGE;
        $error = new ApiError($this->translator->trans($key, [], 'messages', $this->locale($event)), $status, self::refusalDetails($exception));
        $event->setResponse(new JsonResponse($error->toArray(), $status, $exception->getHeaders()));

        return true;
    }

    /**
     * The firewall wraps the exception that a listener or a voter refused the request with.
     *
     * @return array{reason?: string}
     */
    private static function refusalDetails(Throwable $exception): array
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof RefusalReasonInterface) {
                return ['reason' => $cause->refusalReason()];
            }
        }

        return [];
    }

    private function locale(ExceptionEvent $event): string
    {
        return RequestLocale::of($event->getRequest()->attributes->get(RequestLocale::ATTRIBUTE));
    }

    private function getSafeMessage(Throwable $exception, int $status): string
    {
        if ($status < 500) {
            return $exception->getMessage();
        }

        return 'An unexpected error occurred.';
    }
}
