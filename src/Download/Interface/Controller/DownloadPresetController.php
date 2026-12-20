<?php

declare(strict_types=1);

namespace App\Download\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Download\Application\Command\ChangeDownloadPresetCommand;
use App\Download\Application\Command\DeleteDownloadPresetCommand;
use App\Download\Application\Command\SaveDownloadPresetCommand;
use App\Download\Application\Exception\DownloadPresetNameTaken;
use App\Download\Application\Service\DownloadPresets;
use App\Download\Interface\Request\DownloadPresetCreateRequest;
use App\Download\Interface\Request\DownloadPresetUpdateRequest;
use App\Download\Interface\Resource\DownloadPresetResource;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use InvalidArgumentException;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Downloads', description: 'Offline downloads of movies, episodes and disc titles')]
#[IsGranted('ROLE_USER')]
#[Route('/api/devices/{deviceId}/download-presets', name: 'download_preset_', requirements: ['deviceId' => PublicId::PATTERN])]
final readonly class DownloadPresetController
{
    use ApiResponsesTrait;

    public function __construct(
        private DownloadPresets $presets,
        private MessageBusInterface $commandBus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/devices/{deviceId}/download-presets',
        summary: 'List the download presets of one of the caller\'s devices',
        description: 'Answers the device\'s presets, oldest first.',
        parameters: [
            new OA\Parameter(name: 'deviceId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The presets',
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: DownloadPresetResource::class))], required: ['data'])),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The device is not one of the caller\'s', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('', name: 'list', methods: ['GET'])]
    public function list(string $deviceId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $presets = $this->presets->list(Uuid::fromString($user->getId()), PublicId::fromString($deviceId));

        return $presets === null
            ? $this->notFound()
            : $this->json(['data' => DownloadPresetResource::collection($presets)], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[OA\Operation\Post(
        path: '/api/devices/{deviceId}/download-presets',
        summary: 'Save download choices as a preset of one of the caller\'s devices',
        description: 'Stores the choices under a name the device\'s other presets do not have. A preset saved as the default unmarks the device\'s default before it. `POST /api/downloads` starts a download from a preset by its `id`.',
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: DownloadPresetCreateRequest::class))),
        parameters: [
            new OA\Parameter(name: 'deviceId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '201',
                description: 'The preset, saved; `Location` names its route',
                headers: [new OA\Header(header: 'Location', schema: new OA\Schema(type: 'string'))],
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadPresetResource::class)], required: ['data'])),
            ),
            new OA\Response(response: '400', description: 'The choices name a resolution, codec or rate mode no download has, or a quality level outside its range', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The device is not one of the caller\'s', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'The device has a preset of that name (`error.details.reason` `' . DownloadPresetNameTaken::REASON . '`)', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'The request is invalid', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('', name: 'create', methods: ['POST'])]
    public function create(string $deviceId, #[MapRequestPayload] DownloadPresetCreateRequest $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        try {
            $preset = $this->dispatch(new SaveDownloadPresetCommand(
                Uuid::fromString($user->getId()),
                PublicId::fromString($deviceId),
                $request->name,
                $request->choices->choices()->choices(),
                $request->isDefault,
            ));
        } catch (InvalidArgumentException $invalid) {
            return $this->errorResponse($invalid->getMessage());
        }
        $resource = DownloadPresetResource::from($preset);

        return $this->json(['data' => $resource], Response::HTTP_CREATED, [
            'Cache-Control' => 'private, no-store',
            'Location' => '/api/devices/' . $deviceId . '/download-presets/' . $resource['id'],
        ]);
    }

    #[OA\Operation\Patch(
        path: '/api/devices/{deviceId}/download-presets/{presetId}',
        summary: 'Rename a preset of one of the caller\'s devices, or mark or unmark it as the device\'s default',
        description: 'Marking a preset as the default unmarks the device\'s default before it.',
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: DownloadPresetUpdateRequest::class))),
        parameters: [
            new OA\Parameter(name: 'deviceId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'presetId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'The preset as it now stands', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadPresetResource::class)], required: ['data']))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The device is not one of the caller\'s, or has no preset with that ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'Another preset of the device has that name (`error.details.reason` `' . DownloadPresetNameTaken::REASON . '`)', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'The request is invalid', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{presetId}', name: 'update', requirements: ['presetId' => PublicId::PATTERN], methods: ['PATCH'])]
    public function update(string $deviceId, string $presetId, #[MapRequestPayload] DownloadPresetUpdateRequest $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        try {
            $preset = $this->dispatch(new ChangeDownloadPresetCommand(
                Uuid::fromString($user->getId()),
                PublicId::fromString($deviceId),
                PublicId::fromString($presetId),
                $request->name,
                $request->isDefault,
            ));
        } catch (InvalidArgumentException $invalid) {
            return $this->errorResponse($invalid->getMessage());
        }

        return $this->json(['data' => DownloadPresetResource::from($preset)], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[OA\Operation\Delete(
        path: '/api/devices/{deviceId}/download-presets/{presetId}',
        summary: 'Delete a preset of one of the caller\'s devices',
        description: 'A deleted default leaves the device without a default. Downloads started from the preset do not change.',
        parameters: [
            new OA\Parameter(name: 'deviceId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'presetId', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The preset is deleted'),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The device is not one of the caller\'s, or has no preset with that ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{presetId}', name: 'delete', requirements: ['presetId' => PublicId::PATTERN], methods: ['DELETE'])]
    public function delete(string $deviceId, string $presetId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $this->dispatch(new DeleteDownloadPresetCommand(Uuid::fromString($user->getId()), PublicId::fromString($deviceId), PublicId::fromString($presetId)));

        return $this->noContent();
    }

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
}
