<?php

declare(strict_types=1);

namespace App\Media\Interface\Controller;

use App\Media\Interface\Request\CreateReceiverGrantRequest;
use App\Media\Interface\Resource\ReceiverGrantResource;
use App\Session\Application\Port\CompanionAssociationInterface;
use App\Session\Application\Port\ReceiverPlaybackGrantInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Transcode\Application\Port\ReceiverTranscodeDeliveryInterface;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Media', description: 'Media file and streaming endpoints')]
#[Route('/api/companions/{companionId}/receiver-grants', name: 'companion_receiver_grant_')]
final readonly class CompanionReceiverGrantController
{
    use ApiResponsesTrait;

    public function __construct(
        private CompanionAssociationInterface $companions,
        private ReceiverPlaybackGrantInterface $grants,
        private ReceiverTranscodeDeliveryInterface $transcode,
    ) {}

    #[OA\Operation\Post(
        path: '/api/companions/{companionId}/receiver-grants',
        summary: 'Issue a receiver media grant authenticated by the paired companion',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Issued receiver grant',
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: ReceiverGrantResource::class)])),
            ),
            new OA\Response(response: '409', description: 'Companion or destination authority invalid', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('', name: 'create', methods: ['POST'])]
    public function create(string $companionId, #[MapRequestPayload] CreateReceiverGrantRequest $input, Request $request): JsonResponse
    {
        try {
            $authority = $this->companions->authorizeDestination(
                $companionId,
                $request->headers->get('X-Baander-Companion-Credential', ''),
                $input->destinationId,
            );
            $mediaPublicId = PublicId::fromString($input->mediaPublicId);
            $delivery = $input->deliveryDescriptor();
            if ($input->mediaKind === 'video' && $input->delivery === 'hls') {
                $requestId = $input->requestId ?? Uuid::generate()->toString();
                $delivery = ['kind' => 'hls'] + $this->transcode->start($mediaPublicId, $requestId, $input->startOptions());
            }
            $grant = $this->grants->issue(Uuid::fromString($authority['ownerId']), [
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

        return new JsonResponse(['data' => ReceiverGrantResource::from($grant)], 200, ['Cache-Control' => 'private, no-store']);
    }

    #[OA\Operation\Post(
        path: '/api/companions/{companionId}/receiver-grants/{grantId}/renew',
        summary: 'Renew a receiver media grant for a paired companion',
        responses: [new OA\Response(
            response: '200',
            description: 'Renewed receiver grant',
            content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: ReceiverGrantResource::class)])),
        )],
    )]
    #[Route('/{grantId}/renew', name: 'renew', methods: ['POST'])]
    public function renew(string $companionId, string $grantId, Request $request): JsonResponse
    {
        $owner = $this->companionOwner($companionId, $request);
        if ($owner === null) {
            return $this->errorResponse('Companion authority is invalid.', 409);
        }

        return new JsonResponse(['data' => ReceiverGrantResource::from($this->grants->renew($owner, $grantId))], 200, ['Cache-Control' => 'private, no-store']);
    }

    #[OA\Operation\Delete(
        path: '/api/companions/{companionId}/receiver-grants/{grantId}',
        summary: 'Revoke a receiver media grant for a paired companion',
        responses: [new OA\Response(response: '204', description: 'Grant revoked')],
    )]
    #[Route('/{grantId}', name: 'revoke', methods: ['DELETE'])]
    public function revoke(string $companionId, string $grantId, Request $request): JsonResponse
    {
        $owner = $this->companionOwner($companionId, $request);
        if ($owner === null) {
            return $this->errorResponse('Companion authority is invalid.', 409);
        }
        $this->grants->revoke($owner, $grantId);

        return $this->noContent();
    }

    private function companionOwner(string $companionId, Request $request): ?Uuid
    {
        try {
            return Uuid::fromString($this->companions->authorize(
                $companionId,
                $request->headers->get('X-Baander-Companion-Credential', ''),
            )['ownerId']);
        } catch (ConflictException) {
            return null;
        }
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
