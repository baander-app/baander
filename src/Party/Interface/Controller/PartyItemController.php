<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Port\PartyItemDisplayPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Interface\Resource\PartyItemResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * A party's items as its members see them: the current item, the waiting ones and, in the recap, those
 * already played, with the title, artist or series and artwork each showed when it was added. Members
 * see them also from libraries they cannot see; anyone else is answered as for an unknown party.
 */
#[OA\Tag(name: 'Party', description: 'Watch party session endpoints')]
#[Route('/api/party/sessions/{publicId}/items/{itemPublicId}', name: 'party_item_', requirements: [
    'publicId' => PublicId::PATTERN,
    'itemPublicId' => PublicId::PATTERN,
])]
final class PartyItemController
{
    use ApiResponsesTrait;
    use PartyMembershipTrait;

    public function __construct(
        private readonly PartySessionPortInterface $sessionPort,
        private readonly PartyMemberPortInterface $memberPort,
        private readonly PartyItemDisplayPortInterface $items,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/party/sessions/{publicId}/items/{itemPublicId}',
        summary: 'Get a party item as members see it',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'itemPublicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The item',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PartyItemResource::class)]),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '404',
                description: 'The party or the item does not exist, or the caller is not a member of the party',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('', name: 'show', methods: ['GET'])]
    public function show(string $publicId, string $itemPublicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        $item = $session === null || !$this->belongsTo($session->getId(), $user)
            ? null
            : $this->items->item($session->getId(), PublicId::fromString($itemPublicId));
        if ($session === null || $item === null) {
            return $this->notFound();
        }

        return $this->successResponse(PartyItemResource::from([$item, $session->getPublicId()]));
    }

    #[OA\Operation\Get(
        path: '/api/party/sessions/{publicId}/items/{itemPublicId}/artwork',
        summary: 'Get a party item\'s artwork',
        description: 'A song\'s album cover or a video\'s imported artwork, for members whatever libraries they can see.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'itemPublicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'The artwork image', content: new OA\MediaType(mediaType: 'image/*')),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '404',
                description: 'The party or the item does not exist, the caller is not a member of the party, or the party serves no artwork for the item',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/artwork', name: 'artwork', methods: ['GET'])]
    public function artwork(string $publicId, string $itemPublicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): Response
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        $file = $session === null || !$this->belongsTo($session->getId(), $user)
            ? null
            : $this->items->artwork($session->getId(), PublicId::fromString($itemPublicId));
        if ($file === null) {
            return $this->notFound();
        }

        return new BinaryFileResponse($file->path, Response::HTTP_OK, [
            'Content-Type' => $file->mimeType,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], false);
    }
}
