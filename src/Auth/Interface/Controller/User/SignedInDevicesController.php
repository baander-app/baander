<?php

declare(strict_types=1);

namespace App\Auth\Interface\Controller\User;

use App\Auth\Application\Command\OAuth\RevokeSignedInDeviceCommand;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Auth\Application\Query\OAuth\ListSignedInDevicesQuery;
use App\Auth\Domain\Model\OAuth\ValueObject\ChainId;
use App\Auth\Interface\Resource\OAuth\SignedInDeviceResource;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A member's signed-in TVs and apps: the live refresh chains of their non-first-party
 * clients, listed with client name, device name and last use, and revocable one by one.
 */
#[OA\Tag(name: 'Auth', description: 'User registration, login, and profile management')]
#[Route('/api/user/signed-in-devices', name: 'signed_in_device_')]
final class SignedInDevicesController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly Security $security,
        private readonly MessageBusInterface $bus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/user/signed-in-devices',
        summary: 'List the signed-in TVs and apps of the current user',
        description: 'Lists the live refresh chains of the user\'s non-first-party clients, most recently used first. First-party web sessions and other members\' chains are never listed. A chain revokes through DELETE and leaves this list once it ends.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'The signed-in devices',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(ref: SignedInDeviceResource::class),
                            ),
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
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $devices = $this->bus
            ->dispatch(new ListSignedInDevicesQuery(Uuid::fromString($user->getId())))
            ->last(HandledStamp::class)?->getResult();
        assert(is_array($devices));

        return $this->successResponse(SignedInDeviceResource::collection($devices));
    }

    #[OA\Operation\Delete(
        path: '/api/user/signed-in-devices/{chainId}',
        summary: 'Revoke a signed-in TV or app of the current user',
        description: 'Revokes every token of the named live chain and closes its WebSocket connections. Another member\'s chain, a first-party chain, a chain that already ended and an unknown ID all answer 404 and change nothing.',
        parameters: [
            new OA\Parameter(
                name: 'chainId',
                in: 'path',
                description: 'The chain identifier shown by the list',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Signed-in device revoked',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'message' => new OA\Schema(type: 'string', example: 'Signed-in device revoked.'),
                                ],
                                required: ['message'],
                            ),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid chain identifier',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'No live non-first-party chain of this member has that identifier',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{chainId}', name: 'revoke', methods: ['DELETE'])]
    public function revoke(string $chainId): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        try {
            $id = ChainId::fromString($chainId);
        } catch (\InvalidArgumentException) {
            return $this->errorResponse('Invalid signed-in device ID.');
        }

        $revoked = $this->bus
            ->dispatch(new RevokeSignedInDeviceCommand(Uuid::fromString($user->getId()), $id))
            ->last(HandledStamp::class)?->getResult();
        if ($revoked !== true) {
            return $this->notFound('Signed-in device not found.');
        }

        return $this->successResponse(['message' => 'Signed-in device revoked.']);
    }
}
