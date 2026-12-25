<?php

declare(strict_types=1);

namespace App\Download\Interface\Controller;

use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/** For the member's download controllers, which hold a `$commandBus`. */
trait DownloadResponsesTrait
{
    use ApiResponsesTrait;

    /**
     * Dispatches a command and answers its handler's result. An invalid argument the handler threw
     * reaches the caller unwrapped; the shared outcome exceptions reach the exception subscriber.
     */
    private function dispatch(object $command): mixed
    {
        try {
            return $this->commandBus->dispatch($command)->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $failed) {
            $cause = HandlerFailure::cause($failed);

            throw $cause instanceof InvalidArgumentException ? $cause : $failed;
        }
    }

    /**
     * What only its member may keep, and nobody stores.
     *
     * @param array<array-key, mixed> $data
     * @param ?array<string, mixed> $meta
     */
    private function own(array $data, int $status = Response::HTTP_OK, ?string $location = null, ?array $meta = null): JsonResponse
    {
        $body = ['data' => $data, ...($meta === null ? [] : ['meta' => $meta])];
        $headers = ['Cache-Control' => 'private, no-store', ...($location === null ? [] : ['Location' => $location])];

        return $this->json($body, $status, $headers);
    }
}
