<?php

declare(strict_types=1);

namespace App\Media\Interface\Controller;

use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Interface\Request\CreateReceiverGrantRequest;
use App\Media\Interface\Resource\ReceiverGrantResource;
use App\Session\Application\Port\ReceiverPlaybackGrantInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Transcode\Application\Port\ReceiverTranscodeDeliveryInterface;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Media', description: 'Media file and streaming endpoints')]
#[Route('/api/receiver-grants', name: 'receiver_grant_')]
#[IsGranted('ROLE_USER')]
final readonly class ReceiverGrantController
{
    use ApiResponsesTrait;

    public function __construct(
        private MediaReadScopeProviderInterface $scopes,
        private ReceiverPlaybackGrantInterface $grants,
        private ReceiverTranscodeDeliveryInterface $transcode,
    ) {}

    #[OA\Operation\Post(
        path: '/api/receiver-grants',
        summary: 'Issue a scoped receiver media grant',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                schema: new OA\Schema(ref: CreateReceiverGrantRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Issued receiver grant',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: ['data' => new OA\Schema(ref: ReceiverGrantResource::class)],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated'),
            new OA\Response(
                response: '409',
                description: 'The destination or media is not available for this playback session',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '422', description: 'Invalid receiver grant request'),
        ],
    )]
    #[Route('', name: 'create', methods: ['POST'])]
    public function create(#[MapRequestPayload] CreateReceiverGrantRequest $input, Request $request): JsonResponse
    {
        $owner = $this->scopes->current()->getActorId();
        if ($owner === null) {
            return $this->unauthorized();
        }
        try {
            $mediaPublicId = PublicId::fromString($input->mediaPublicId);
            $delivery = $input->deliveryDescriptor();
            if ($input->mediaKind === 'video' && $input->delivery === 'hls') {
                $requestId = $input->requestId ?? Uuid::generate()->toString();
                $delivery = ['kind' => 'hls'] + $this->transcode->start($mediaPublicId, $requestId, $input->startOptions());
            }
            $grant = $this->grants->issue($owner, [
                'destinationId' => $input->destinationId,
                'mediaKind' => $input->mediaKind,
                'mediaPublicId' => $mediaPublicId->toString(),
                'delivery' => $delivery,
                'lifetimeSeconds' => $input->lifetimeSeconds,
            ]);
        } catch (\InvalidArgumentException $error) {
            return $this->errorResponse($error->getMessage());
        }
        $grant['url'] = self::deliveryUrl($grant);
        $response = new JsonResponse(['data' => ReceiverGrantResource::from($grant)], 200, ['Cache-Control' => 'private, no-store']);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[OA\Operation\Post(
        path: '/api/receiver-grants/{grantId}/renew',
        summary: 'Renew an active receiver media grant',
        parameters: [
            new OA\Parameter(name: 'grantId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Renewed receiver grant',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: ['data' => new OA\Schema(ref: ReceiverGrantResource::class)],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated'),
            new OA\Response(
                response: '409',
                description: 'The grant is inactive, expired, revoked or its playback permission was removed',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '422', description: 'Invalid grant identifier'),
        ],
    )]
    #[Route('/{grantId}/renew', name: 'renew', methods: ['POST'])]
    public function renew(string $grantId): JsonResponse
    {
        $owner = $this->scopes->current()->getActorId();
        if ($owner === null) {
            return $this->unauthorized();
        }
        try {
            $grant = $this->grants->renew($owner, $grantId);
        } catch (\InvalidArgumentException $error) {
            return $this->errorResponse($error->getMessage());
        }

        return new JsonResponse(['data' => ReceiverGrantResource::from($grant)], 200, ['Cache-Control' => 'private, no-store']);
    }

    #[OA\Operation\Delete(
        path: '/api/receiver-grants/{grantId}',
        summary: 'Revoke a receiver media grant',
        parameters: [
            new OA\Parameter(name: 'grantId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: '204', description: 'Grant revoked'),
            new OA\Response(response: '401', description: 'Not authenticated'),
            new OA\Response(response: '422', description: 'Invalid grant identifier'),
        ],
    )]
    #[Route('/{grantId}', name: 'revoke', methods: ['DELETE'])]
    public function revoke(string $grantId): JsonResponse
    {
        $owner = $this->scopes->current()->getActorId();
        if ($owner === null) {
            return $this->unauthorized();
        }
        try {
            $this->grants->revoke($owner, $grantId);
        } catch (\InvalidArgumentException $error) {
            return $this->errorResponse($error->getMessage());
        }

        return $this->noContent();
    }

    /** @param array<string,mixed> $grant */
    private static function deliveryUrl(array $grant): string
    {
        $path = match (true) {
            $grant['mediaKind'] === 'song' => '/api/receiver/track',
            $grant['mediaKind'] === 'spoken' => '/api/receiver/spoken',
            ($grant['delivery']['kind'] ?? 'original') === 'hls' => '/api/receiver/transcode/' . $grant['mediaPublicId'] . '/master.m3u8',
            default => '/api/receiver/video',
        };

        return $path . '?' . http_build_query(['token' => $grant['token']]);
    }
}
