<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Catalog\Application\Command\Intro\RequestSeasonIntroCommand;
use App\Catalog\Application\Command\Intro\SetEpisodeIntroCommand;
use App\Catalog\Application\Command\Intro\UpdateIntroSettingsCommand;
use App\Catalog\Application\Query\Intro\ReadIntroSettingsQuery;
use App\Catalog\Application\Query\Intro\InspectSeasonIntroQuery;
use App\Catalog\Interface\Request\IntroSettingsRequest;
use App\Catalog\Interface\Request\IntroCorrectionRequest;
use App\Shared\Interface\Attribute\CliCounterpart;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Catalog\Interface\Resource\IntroDecisionResource;
use App\Catalog\Interface\Resource\IntroSettingsResource;
use App\Catalog\Interface\Resource\IntroSeasonResource;
use App\Catalog\Interface\Resource\IntroQueuedResource;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Catalog', description: 'Album, artist, song, movie, and genre management endpoints')]
#[Route('/api/admin/library/{libraryId}', name: 'admin_intro_')]
#[IsGranted('ROLE_ADMIN')]
final readonly class IntroAdministrationController
{
    use ApiResponsesTrait;

    public function __construct(private MessageBusInterface $bus)
    {
    }


    #[OA\Operation\Get(
        path: '/api/admin/library/{libraryId}/intro-analysis',
        summary: 'Read intro analysis settings and seasons',
        parameters: [
            new OA\Parameter(name: 'libraryId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Intro administration result',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: ['data' => new OA\Schema(ref: IntroSettingsResource::class)],
                    required: ['data'],
                )),
            ),
            new OA\Response(
                response: 403,
                description: 'Administrator access required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 404,
                description: 'Library, season or edition not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 409,
                description: 'Disabled analysis or changed edition',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 422,
                description: 'Invalid intro input',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/intro-analysis', name: 'settings', methods: ['GET'])]
    #[CliCounterpart('app:library:intro')]
    public function settings(
        string $libraryId,
    ): JsonResponse {
        $message = new ReadIntroSettingsQuery(
            $libraryId,
        );

        return $this->successResponse(IntroSettingsResource::from($this->dispatch($message)), 200);
    }

    #[OA\Operation\Put(
        path: '/api/admin/library/{libraryId}/intro-analysis',
        summary: 'Update intro analysis settings',
        parameters: [
            new OA\Parameter(name: 'libraryId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: IntroSettingsRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Intro administration result',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: ['data' => new OA\Schema(ref: IntroSettingsResource::class)],
                    required: ['data'],
                )),
            ),
            new OA\Response(
                response: 403,
                description: 'Administrator access required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 404,
                description: 'Library, season or edition not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 409,
                description: 'Disabled analysis or changed edition',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 422,
                description: 'Invalid intro input',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/intro-analysis', name: 'update', methods: ['PUT'])]
    #[CliCounterpart('app:library:intro')]
    public function update(
        string $libraryId,
        #[MapRequestPayload] IntroSettingsRequest $request,
    ): JsonResponse {
        $message = new UpdateIntroSettingsCommand(
            $libraryId,
            $request->enabled,
        );

        return $this->successResponse(IntroSettingsResource::from($this->dispatch($message)), 200);
    }

    #[OA\Operation\Get(
        path: '/api/admin/library/{libraryId}/season/{seasonId}/intro',
        summary: 'Inspect intro decisions for a season',
        parameters: [
            new OA\Parameter(name: 'libraryId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'seasonId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Intro administration result',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: ['data' => new OA\Schema(ref: IntroSeasonResource::class)],
                    required: ['data'],
                )),
            ),
            new OA\Response(
                response: 403,
                description: 'Administrator access required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 404,
                description: 'Library, season or edition not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 409,
                description: 'Disabled analysis or changed edition',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 422,
                description: 'Invalid intro input',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/season/{seasonId}/intro', name: 'inspect', methods: ['GET'])]
    #[CliCounterpart('app:season:intro:show')]
    public function inspect(
        string $libraryId,
        string $seasonId,
    ): JsonResponse {
        $message = new InspectSeasonIntroQuery(
            $libraryId,
            $seasonId,
        );

        return $this->successResponse(IntroSeasonResource::from($this->dispatch($message)), 200);
    }

    #[OA\Operation\Post(
        path: '/api/admin/library/{libraryId}/season/{seasonId}/intro/analyze',
        summary: 'Queue fresh intro analysis for a season',
        parameters: [
            new OA\Parameter(name: 'libraryId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'seasonId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: 202,
                description: 'Intro administration result',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: ['data' => new OA\Schema(ref: IntroQueuedResource::class)],
                    required: ['data'],
                )),
            ),
            new OA\Response(
                response: 403,
                description: 'Administrator access required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 404,
                description: 'Library, season or edition not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 409,
                description: 'Disabled analysis or changed edition',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 422,
                description: 'Invalid intro input',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/season/{seasonId}/intro/analyze', name: 'analyze', methods: ['POST'])]
    #[CliCounterpart('app:season:intro:analyze')]
    public function analyze(
        string $libraryId,
        string $seasonId,
    ): JsonResponse {
        $message = new RequestSeasonIntroCommand(
            $libraryId,
            $seasonId,
        );

        return $this->successResponse(IntroQueuedResource::from($this->dispatch($message)), 202);
    }

    #[OA\Operation\Put(
        path: '/api/admin/library/{libraryId}/season/{seasonId}/intro/{episodeId}/placements/{placementId}',
        summary: 'Correct an intro for one episode edition',
        parameters: [
            new OA\Parameter(name: 'libraryId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'seasonId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'episodeId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'placementId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: IntroCorrectionRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Intro administration result',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: ['data' => new OA\Schema(ref: IntroDecisionResource::class)],
                    required: ['data'],
                )),
            ),
            new OA\Response(
                response: 403,
                description: 'Administrator access required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 404,
                description: 'Library, season or edition not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 409,
                description: 'Disabled analysis or changed edition',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 422,
                description: 'Invalid intro input',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/season/{seasonId}/intro/{episodeId}/placements/{placementId}', name: 'correct', methods: ['PUT'])]
    #[CliCounterpart('app:episode:intro:set')]
    public function correct(
        string $libraryId,
        string $seasonId,
        string $episodeId,
        string $placementId,
        #[MapRequestPayload] IntroCorrectionRequest $request,
    ): JsonResponse {
        $message = new SetEpisodeIntroCommand(
            $libraryId,
            $seasonId,
            $episodeId,
            $placementId,
            $request->noIntro,
            $request->startSeconds,
            $request->endSeconds,
        );

        return $this->successResponse(IntroDecisionResource::from($this->dispatch($message)), 200);
    }

    /** @return array<string, mixed> */
    private function dispatch(object $message): array
    {
        return $this->bus->dispatch($message)->last(HandledStamp::class)?->getResult() ?? [];
    }
}
