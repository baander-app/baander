<?php

declare(strict_types=1);

namespace App\Download\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Download\Application\DTO\DownloadEstimateAnswer;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\DTO\RequestedDownloadSelection;
use App\Download\Application\Service\DownloadChoices;
use App\Download\Application\Service\DownloadEstimator;
use App\Download\Interface\Request\DownloadChoicesRequest;
use App\Download\Interface\Request\DownloadEstimateRequest;
use App\Download\Interface\Resource\DownloadChoicesResource;
use App\Download\Interface\Resource\DownloadEstimateResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use InvalidArgumentException;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Downloads', description: 'Offline downloads of movies, episodes and disc titles')]
#[IsGranted('ROLE_USER')]
final readonly class DownloadController
{
    use ApiResponsesTrait;

    public function __construct(
        private DownloadChoices $choices,
        private DownloadEstimator $estimator,
    ) {
    }

    #[OA\Operation\Post(
        path: '/api/downloads/choices',
        summary: 'List the choices a download of a video to a device offers',
        description: 'Answers every resolution, codec, rate mode, HDR option and track for the video and the device the request describes, each unavailable one with the reason it is missing. A member whose download permission is off is answered with every option refused as `downloads_disabled`. Nothing is stored.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: DownloadChoicesRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The choices',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: ['data' => new OA\Schema(ref: DownloadChoicesResource::class)],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(response: '400', description: 'A capability name is not a canonical lowercase codec, container or pixel format name', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '403',
                description: 'The caller never downloads: a guest account (`error.details.reason` `guest_account`) or a disabled one (`account_disabled`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '404', description: 'The caller\'s own libraries do not hold the video; a party\'s playback grant does not count', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'The request is invalid', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/api/downloads/choices', name: 'download_choices', methods: ['POST'])]
    public function choices(#[MapRequestPayload] DownloadChoicesRequest $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        try {
            $device = $request->device->device();
        } catch (InvalidArgumentException $invalid) {
            return $this->errorResponse($invalid->getMessage());
        }
        $choices = $this->choices->choices(Uuid::fromString($user->getId()), PublicId::fromString($request->video), $device);

        if ($choices === DownloadRefusal::MediaUnavailable) {
            return $this->notFound();
        }
        if ($choices instanceof DownloadRefusal) {
            return $this->errorResponse($this->trans('errors.forbidden.default'), Response::HTTP_FORBIDDEN, ['reason' => $choices->value]);
        }

        return $this->json(['data' => DownloadChoicesResource::from($choices)], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[OA\Operation\Post(
        path: '/api/downloads/estimates',
        summary: 'Estimate a download\'s size and quality',
        description: 'Estimates a selection the choices offer the device. The Original, the bitrate mode and the size mode answer 200 at once with a computed size. A quality level answers 202 with an estimate a media worker measures by sample encodes in a download slot, scored with the VMAF model for the device\'s screen class; read it on its own route until it is `ready`. A selection whose samples and model were measured within 30 days answers 200 with that result. The member\'s other waiting or running estimate is cancelled. A quality-level download created without an estimate measures its samples first, as its `sampling` stage.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: DownloadEstimateRequest::class)),
        ),
        responses: [
            new OA\Response(response: '200', description: 'The estimate, ready', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadEstimateResource::class)], required: ['data']))),
            new OA\Response(
                response: '202',
                description: 'The measured estimate, waiting for a download slot or running; `Location` names its route',
                headers: [new OA\Header(header: 'Location', schema: new OA\Schema(type: 'string'))],
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadEstimateResource::class)], required: ['data'])),
            ),
            new OA\Response(response: '400', description: 'A capability name is not canonical, a conversion misses a field or names a quality level outside 1 to ' . RequestedDownloadSelection::QUALITY_LEVELS . ', or the selection names a resolution, codec or audio track the video does not have', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '403',
                description: 'The caller never downloads: a guest account (`error.details.reason` `guest_account`), a disabled one (`account_disabled`) or one whose download permission is off (`downloads_disabled`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '404', description: 'The caller\'s own libraries do not hold the video, or its file cannot be read', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '422',
                description: 'The request is invalid, or the choices do not offer the selection: `error.details.reason` is the choice\'s reason',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/downloads/estimates', name: 'download_estimate_create', methods: ['POST'])]
    public function createEstimate(#[MapRequestPayload] DownloadEstimateRequest $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        try {
            $answer = $this->estimator->estimate(
                Uuid::fromString($user->getId()),
                PublicId::fromString($request->video),
                $request->device->device(),
                $request->device->screenClass,
                $request->selection->selection(),
            );
        } catch (InvalidArgumentException $invalid) {
            return $this->errorResponse($invalid->getMessage());
        }

        return match (true) {
            $answer === DownloadRefusal::MediaUnavailable => $this->notFound(),
            $answer instanceof DownloadRefusal => $this->errorResponse($this->trans('errors.forbidden.default'), Response::HTTP_FORBIDDEN, ['reason' => $answer->value]),
            $answer instanceof DownloadChoiceReason => $this->errorResponse($this->trans('errors.validation.failed'), Response::HTTP_UNPROCESSABLE_ENTITY, ['reason' => $answer->value]),
            default => $this->estimateResponse($answer),
        };
    }

    #[OA\Operation\Get(
        path: '/api/downloads/estimates/{estimate}',
        summary: 'Read a measured download estimate',
        description: 'Answers one of the caller\'s measured estimates as it stands: waiting with its queue position, running with its progress, or ended.',
        parameters: [
            new OA\Parameter(name: 'estimate', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'The estimate', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadEstimateResource::class)], required: ['data']))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The caller has no estimate with that ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/api/downloads/estimates/{estimate}', name: 'download_estimate_show', requirements: ['estimate' => PublicId::PATTERN], methods: ['GET'])]
    public function showEstimate(string $estimate, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $answer = $this->estimator->show(Uuid::fromString($user->getId()), PublicId::fromString($estimate));

        return $answer === null ? $this->notFound() : $this->json(['data' => DownloadEstimateResource::from($answer)], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function estimateResponse(DownloadEstimateAnswer $answer): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($answer->pending() && $answer->estimate !== null) {
            $headers['Location'] = '/api/downloads/estimates/' . $answer->estimate->toString();
        }

        return $this->json(['data' => DownloadEstimateResource::from($answer)], $answer->pending() ? Response::HTTP_ACCEPTED : Response::HTTP_OK, $headers);
    }
}
