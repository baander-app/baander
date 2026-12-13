<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\SavePartyRecapAsPlaylistCommand;
use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\DTO\PartyRecapPlaylist;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Service\PartyRecaps;
use App\Party\Interface\Request\SavePartyRecapRequest;
use App\Party\Interface\Resource\PartyRecapPlaylistResource;
use App\Party\Interface\Resource\PartyRecapResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * An ended party's recap. Everyone who took part reads it for 30 days after the end, or while its
 * party room exists, whether they stayed to the end or left before, unless they were removed;
 * anyone else gets the answer for a party that does not exist. A jam's recap saves as a playlist of the caller's.
 */
#[OA\Tag(name: 'Party', description: 'Watch party session endpoints')]
#[Route('/api/party/sessions/{publicId}/recap', name: 'party_recap_')]
final class PartyRecapController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly MessageBusInterface $commandBus,
        private readonly PartySessionPortInterface $sessionPort,
        private readonly PartyRecaps $recaps,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/party/sessions/{publicId}/recap',
        summary: 'Read an ended party\'s recap',
        description: 'Lists what the party played and skipped, in queue order, with each item\'s title, subtitle and adder as they were when it was added. The preview\'s `recap` field says whether the caller reads it.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Success',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PartyRecapResource::class)]),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist, has not ended, ended more than 30 days ago outside a party room, or the caller took no part in it or was removed from it', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('', name: 'show', methods: ['GET'])]
    public function show(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $party = $this->settled($publicId);
        $recap = $party === null ? null : $this->recaps->forViewer($party->session, Uuid::fromString($user->getId()), $party->observedAt);

        return $recap === null ? $this->notFound() : $this->successResponse(PartyRecapResource::from($recap));
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/recap/playlist',
        summary: 'Save a jam\'s recap as a playlist',
        description: 'Creates a private playlist of the caller\'s from the songs of the recap they see in their own libraries, each once, in the order the jam reached them. The other items, songs another member brought from a library the caller cannot see among them, are listed as unavailable.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(ref: SavePartyRecapRequest::class)),
        ),
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '201',
                description: 'Created',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PartyRecapPlaylistResource::class)]),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The caller does not read the session\'s recap: it does not exist, has not ended, ended more than 30 days ago outside a party room, or the caller took no part in it or was removed from it', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'The caller already owns the most playlists an owner may keep (`error.details.reason` `playlist_limit`)', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'Validation error, or the party is a watch party, whose recap does not save as a playlist', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/playlist', name: 'playlist', methods: ['POST'])]
    public function saveAsPlaylist(string $publicId, #[MapRequestPayload] SavePartyRecapRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $party = $this->settled($publicId);
        if ($party === null) {
            return $this->notFound();
        }

        $command = new SavePartyRecapAsPlaylistCommand($party->session->getId(), Uuid::fromString($user->getId()), $payload->name);
        $playlist = $this->commandBus->dispatch($command)->last(HandledStamp::class)?->getResult();
        if (!$playlist instanceof PartyRecapPlaylist) {
            throw new \LogicException('Saving a recap returned no playlist.');
        }

        return $this->successResponse(PartyRecapPlaylistResource::from($playlist), Response::HTTP_CREATED);
    }

    /**
     * The party after everything that fell due on its timeline, so a party whose end fell due
     * has ended; null when it does not exist.
     *
     * @return ?PartyTurnResult<mixed>
     */
    private function settled(string $publicId): ?PartyTurnResult
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null) {
            return null;
        }

        /** @var PartyTurnResult<mixed> $party */
        $party = $this->commandBus->dispatch(new SettlePartyCommand($session->getId()))->last(HandledStamp::class)?->getResult();

        return $party;
    }
}
