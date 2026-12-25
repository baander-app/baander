<?php

declare(strict_types=1);

namespace App\Auth\Interface\Controller\User;

use App\Auth\Application\Command\AppKey\CreateAppKeyCommand;
use App\Auth\Application\Command\AppKey\RevokeAppKeyCommand;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Auth\Application\Query\AppKey\ListAppKeysQuery;
use App\Auth\Interface\Request\Passkey\StepUpPasskeyRequest;
use App\Auth\Interface\Request\User\CreateAppKeyRequest;
use App\Auth\Interface\Resource\AppKeyResource;
use App\Auth\Interface\Resource\CreatedAppKeyResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The keys a member makes for their music apps, one per app, which sign in to the
 * Subsonic-compatible API and nothing else.
 */
#[OA\Tag(name: 'Auth', description: 'User registration, login, and profile management')]
#[Route('/api/user/app-keys', name: 'app_key_')]
final class AppKeyController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly Security $security,
        private readonly MessageBusInterface $bus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/user/app-keys',
        summary: 'List the app keys of the current user',
        description: 'Newest first. A change of the password, the second factor, a passkey or the email address ends every key, so the list is empty afterwards.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'The app keys, without the keys themselves',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AppKeyResource::class)),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $userId = $this->currentUserId();
        if ($userId === null) {
            return $this->unauthorized();
        }

        $keys = $this->bus->dispatch(new ListAppKeysQuery($userId))->last(HandledStamp::class)?->getResult();
        assert(is_array($keys));

        return AppKeyResource::collection($keys) |> $this->successResponse(...);
    }

    #[OA\Operation\Post(
        path: '/api/user/app-keys',
        summary: 'Make an app key',
        description: 'Needs a verified email address, answered otherwise with 403 and `details.reason` `email_unverified`. Needs the current password, plus a current TOTP code when TOTP is on; a wrong password and a missing or wrong code get the same 422 with `details.reason` `step_up_failed`. Instead of the password and code, `passkey` may carry an assertion that answers `POST /api/auth/passkey/step-up/options`; one that fails gets the same 422. The answer holds the key, which no other answer returns. It signs an app in to the Subsonic-compatible API under `/rest/`, as its API key or in place of a password, and nowhere else.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                schema: new OA\Schema(ref: CreateAppKeyRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'The new app key',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: CreatedAppKeyResource::class),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Not authenticated, or the credentials changed while the key was made (reason credentials_changed); no key was made',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The email address is unverified (`details.reason` `email_unverified`)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The user already has 20 app keys (reason app_key_limit)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error, or the step-up proof is wrong',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
            new OA\Response(
                response: '429',
                description: 'Too many step-up attempts for this account',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '503',
                description: StepUpPasskeyRequest::UNAVAILABLE,
                headers: [
                    new OA\Header(
                        header: 'Retry-After',
                        description: 'Seconds to wait before retrying',
                        schema: new OA\Schema(type: 'integer', example: 1),
                    ),
                ],
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('', name: 'create', methods: ['POST'])]
    public function create(#[MapRequestPayload] CreateAppKeyRequest $payload): JsonResponse
    {
        $userId = $this->currentUserId();
        if ($userId === null) {
            return $this->unauthorized();
        }

        $created = $this->bus
            ->dispatch(new CreateAppKeyCommand($userId, trim($payload->name), $payload->stepUp()))
            ->last(HandledStamp::class)?->getResult();
        $response = $this->successResponse(CreatedAppKeyResource::from($created), Response::HTTP_CREATED);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[OA\Operation\Delete(
        path: '/api/user/app-keys/{publicId}',
        summary: 'Revoke an app key of the current user',
        description: 'The next request with the key is refused. Another member\'s key and an unknown ID both answer 404.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'The ID shown by the list',
                required: true,
                schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'App key revoked'),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'The user has no app key with this ID',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'revoke', requirements: ['publicId' => PublicId::PATTERN], methods: ['DELETE'])]
    public function revoke(string $publicId): JsonResponse
    {
        $userId = $this->currentUserId();
        if ($userId === null) {
            return $this->unauthorized();
        }

        $revoked = $this->bus
            ->dispatch(new RevokeAppKeyCommand($userId, PublicId::fromString($publicId)))
            ->last(HandledStamp::class)?->getResult();

        return $revoked === true ? $this->noContent() : $this->notFound();
    }

    private function currentUserId(): ?Uuid
    {
        $user = $this->security->getUser();

        return $user instanceof AuthenticatedUserIdentityInterface ? $user->getId() |> Uuid::fromString(...) : null;
    }
}
