<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\UserPreference\Application\Port\SubtitlePreferencesPortInterface;
use App\UserPreference\Interface\Request\ResetSeriesSubtitlePreferenceRequest;
use App\UserPreference\Interface\Request\SaveSeriesSubtitlePreferenceRequest;
use App\UserPreference\Interface\Resource\SubtitleSelectionResource;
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
#[Route('/api/user/subtitle-preferences', name: 'subtitle_preferences_')]
final readonly class SubtitlePreferencesController
{
    use ApiResponsesTrait;

    public function __construct(private Security $security, private SubtitlePreferencesPortInterface $preferences)
    {
    }

    #[Route('', name: 'read', methods: ['GET'])]
    #[OA\Operation\Get(path: '/api/user/subtitle-preferences', summary: 'Resolve subtitles for the current video and optional episode', parameters: [
        new OA\Parameter(name: 'videoId', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        new OA\Parameter(name: 'episodeId', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
    ], responses: [new OA\Response(response: '200', description: 'Remembered and effective subtitle selection', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: SubtitleSelectionResource::class)])))])]
    public function read(Request $request): JsonResponse
    {
        $episode = $request->query->has('episodeId') ? $this->identifier($request, 'episodeId') : null;
        return $this->successResponse(SubtitleSelectionResource::from($this->preferences->read($this->userId(), $episode, $this->identifier($request, 'videoId'))));
    }

    #[Route('/series', name: 'save', methods: ['PUT'])]
    #[OA\Operation\Put(path: '/api/user/subtitle-preferences/series', summary: 'Remember a subtitle track or Off for this series', parameters: [
        new OA\Parameter(name: 'videoId', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        new OA\Parameter(name: 'episodeId', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
    ], requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: SaveSeriesSubtitlePreferenceRequest::class))), responses: [new OA\Response(response: '200', description: 'Saved series subtitle choice', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: SubtitleSelectionResource::class)])))])]
    public function save(Request $request, #[MapRequestPayload] SaveSeriesSubtitlePreferenceRequest $input): JsonResponse
    {
        return $this->successResponse(SubtitleSelectionResource::from($this->preferences->save($this->userId(), $this->identifier($request, 'episodeId'), $this->identifier($request, 'videoId'), $input->trackKey, $input->expectedVersion)));
    }

    #[Route('/series', name: 'reset', methods: ['DELETE'])]
    #[OA\Operation\Delete(path: '/api/user/subtitle-preferences/series', summary: 'Restore account subtitle defaults for this series', parameters: [
        new OA\Parameter(name: 'videoId', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        new OA\Parameter(name: 'episodeId', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
    ], requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: ResetSeriesSubtitlePreferenceRequest::class))), responses: [new OA\Response(response: '200', description: 'Series now follows account defaults', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: SubtitleSelectionResource::class)])))])]
    public function reset(Request $request, #[MapRequestPayload] ResetSeriesSubtitlePreferenceRequest $input): JsonResponse
    {
        return $this->successResponse(SubtitleSelectionResource::from($this->preferences->reset($this->userId(), $this->identifier($request, 'episodeId'), $this->identifier($request, 'videoId'), $input->expectedVersion)));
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
