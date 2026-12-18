<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\UserPreference\Application\Port\AudioTrackPreferencesPortInterface;
use App\UserPreference\Interface\Request\ResetSeriesAudioPreferenceRequest;
use App\UserPreference\Interface\Request\SaveSeriesAudioPreferenceRequest;
use App\UserPreference\Interface\Resource\AudioSelectionResource;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[OA\Tag(name: 'User Preferences', description: 'User preference management endpoints')]
#[Route('/api/user/audio-track-preferences', name: 'audio_track_preferences_')]
final readonly class AudioTrackPreferencesController
{
    use ApiResponsesTrait;

    public function __construct(private Security $security, private AudioTrackPreferencesPortInterface $preferences)
    {
    }

    #[Route('', name: 'read', methods: ['GET'])]
    #[OA\Operation\Get(path: '/api/user/audio-track-preferences', summary: 'Resolve an audio track for the current video and optional episode', parameters: [
        new OA\Parameter(name: 'videoId', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        new OA\Parameter(name: 'episodeId', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
    ], responses: [new OA\Response(response: '200', description: 'Remembered and effective audio selection', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AudioSelectionResource::class)])))])]
    public function read(Request $request): JsonResponse
    {
        $episode = $request->query->has('episodeId') ? $this->identifier($request, 'episodeId') : null;
        return $this->successResponse(AudioSelectionResource::from($this->preferences->read($this->userId(), $episode, $this->identifier($request, 'videoId'))));
    }

    #[Route('/series', name: 'save', methods: ['PUT'])]
    #[OA\Operation\Put(path: '/api/user/audio-track-preferences/series', summary: 'Remember an audio track for this series', parameters: [
        new OA\Parameter(name: 'videoId', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        new OA\Parameter(name: 'episodeId', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
    ], requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: SaveSeriesAudioPreferenceRequest::class))), responses: [new OA\Response(response: '200', description: 'Saved series audio choice', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AudioSelectionResource::class)])))])]
    public function save(Request $request, #[MapRequestPayload] SaveSeriesAudioPreferenceRequest $input): JsonResponse
    {
        return $this->successResponse(AudioSelectionResource::from($this->preferences->save($this->userId(), $this->identifier($request, 'episodeId'), $this->identifier($request, 'videoId'), $input->trackKey, $input->expectedVersion)));
    }

    #[Route('/series', name: 'reset', methods: ['DELETE'])]
    #[OA\Operation\Delete(path: '/api/user/audio-track-preferences/series', summary: 'Restore the source audio default for this series', parameters: [
        new OA\Parameter(name: 'videoId', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        new OA\Parameter(name: 'episodeId', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
    ], requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: ResetSeriesAudioPreferenceRequest::class))), responses: [new OA\Response(response: '200', description: 'Series now follows the source audio default', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AudioSelectionResource::class)])))])]
    public function reset(Request $request, #[MapRequestPayload] ResetSeriesAudioPreferenceRequest $input): JsonResponse
    {
        return $this->successResponse(AudioSelectionResource::from($this->preferences->reset($this->userId(), $this->identifier($request, 'episodeId'), $this->identifier($request, 'videoId'), $input->expectedVersion)));
    }

    private function identifier(Request $request, string $key): PublicId
    {
        $value = $request->query->get($key);
        if (!is_string($value) || preg_match(PublicId::REGEX, $value) !== 1) {
            throw new InvalidInputException('A valid ' . $key . ' is required.');
        }
        return PublicId::fromString($value);
    }

    private function userId(): Uuid
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            throw new \LogicException('The authenticated member identity is unavailable.');
        }
        return Uuid::fromString($user->getId());
    }
}
