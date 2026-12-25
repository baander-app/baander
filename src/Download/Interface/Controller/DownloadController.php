<?php

declare(strict_types=1);

namespace App\Download\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Download\Application\Command\CancelDownloadCommand;
use App\Download\Application\Command\RequestDownloadCommand;
use App\Download\Application\Command\RetryDownloadCommand;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Download\Application\DTO\DownloadEstimateAnswer;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\DTO\DownloadView;
use App\Download\Application\DTO\RequestedDownload;
use App\Download\Application\Service\DownloadChoices;
use App\Download\Application\Service\DownloadEstimator;
use App\Download\Application\Service\DownloadListing;
use App\Download\Interface\Request\DownloadChoicesRequest;
use App\Download\Interface\Request\DownloadCreateRequest;
use App\Download\Interface\Request\DownloadEstimateRequest;
use App\Download\Interface\Resource\DownloadChoicesResource;
use App\Download\Interface\Resource\DownloadEstimateResource;
use App\Download\Interface\Resource\DownloadResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\Request\QueryParameters;
use InvalidArgumentException;
use LogicException;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Downloads', description: 'Offline downloads of movies, episodes and disc titles')]
#[IsGranted('ROLE_USER')]
final readonly class DownloadController
{
    use DownloadResponsesTrait;

    public function __construct(
        private DownloadChoices $choices,
        private DownloadEstimator $estimator,
        private DownloadListing $listing,
        private MessageBusInterface $commandBus,
    ) {
    }

    #[OA\Operation\Post(
        path: '/api/downloads',
        summary: 'Start a download of a video to one of the caller\'s devices',
        description: 'Checks the selection, or the selection one of the device\'s presets resolves to, against the choices the video offers the device, pins the source file and queues the download. A conversion reserves 2.2 times its estimated size in the download storage before its first encode: the computed size of the bitrate and size modes, or a quality level\'s estimate measured within 30 days. A quality level without one measures its samples first, as its `sampling` stage, and reserves from them. A download the storage cannot hold yet waits as `queued` with `reason` `storage`; one whose reservation alone exceeds the storage limit is `failed` with `server_storage_full`. An Original is the source file itself, prepared by its checksum. A repeat of a `requestId` answers the download the first request created, as it stands, with 200.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: DownloadCreateRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'The download, created; `Location` names its route',
                headers: [new OA\Header(header: 'Location', schema: new OA\Schema(type: 'string'))],
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadResource::class)], required: ['data'])),
            ),
            new OA\Response(response: '200', description: 'The download an earlier request with the `requestId` created', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadResource::class)], required: ['data']))),
            new OA\Response(response: '400', description: 'A capability name is not canonical, a conversion misses a field, names a rate outside its mode\'s range or a track twice, or the selection names a resolution, codec or track the video does not have, an image subtitle as a soft track, or no audio track of a video with audio', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '403',
                description: 'The caller never downloads: a guest account (`error.details.reason` `guest_account`), a disabled one (`account_disabled`) or one whose download permission is off (`downloads_disabled`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '404', description: 'The caller\'s own libraries do not hold the video, or its file cannot be read', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '409',
                description: 'The caller has as many downloads queued, preparing or paused as their limit allows (`error.details.reason` `active_limit`), or the choices do not offer what the preset resolves to: `error.details.reason` is the choice\'s reason, or `rate_too_low` when its audio tracks alone take the bitrate or the size',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'The request is invalid or names both or neither of `selection` and `presetId`, `deviceId` is not one of the caller\'s devices (`error.details.reason` `unknown_device`), `presetId` is not one of the device\'s presets (`unknown_preset`), or the choices do not offer the selection: `error.details.reason` is the choice\'s reason, or `rate_too_low` when its audio tracks alone take the bitrate or the size',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/downloads', name: 'download_create', methods: ['POST'])]
    public function create(#[MapRequestPayload] DownloadCreateRequest $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        try {
            $answer = $this->dispatch(new RequestDownloadCommand(
                Uuid::fromString($user->getId()),
                PublicId::fromString($request->video),
                PublicId::fromString($request->deviceId),
                $request->device->device(),
                $request->selection === null ? PublicId::fromString((string) $request->presetId) : $request->selection->selection()->selection(),
                strtolower($request->requestId),
            ));
        } catch (InvalidArgumentException $invalid) {
            return $this->errorResponse($invalid->getMessage());
        }

        return match (true) {
            $answer === DownloadRefusal::MediaUnavailable => $this->notFound(),
            $answer instanceof DownloadRefusal => $this->refused($answer),
            $answer instanceof DownloadChoiceReason => $this->notOffered($answer, $request->presetId === null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_CONFLICT),
            $answer instanceof RequestedDownload => $this->requested($answer),
            default => throw new LogicException('A download request answers a download or a refusal.'),
        };
    }

    #[OA\Operation\Get(
        path: '/api/downloads',
        summary: 'List the caller\'s downloads',
        description: 'Answers the caller\'s downloads, newest first, each as it stands, to one device or to all of them. Without `list`, ended downloads stay listed.',
        parameters: [
            new OA\Parameter(
                name: 'device',
                in: 'query',
                description: 'Public ID of one of the caller\'s devices, to list only its downloads',
                required: false,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
            new OA\Parameter(
                name: 'list',
                in: 'query',
                description: '`kept` for the downloads the server prepares or keeps a file for: queued, preparing, paused, ready and fetched ones. `undelivered` for those that ended without a device having the file: failed, cancelled by anyone but the caller, or released before a device fetched them. Every download when absent',
                required: false,
                schema: new OA\Schema(type: 'string', enum: DownloadListing::GROUPS),
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Downloads per page; the whole list when absent',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: DownloadListing::MAXIMUM_LIMIT),
            ),
            new OA\Parameter(
                name: 'cursor',
                in: 'query',
                description: 'The `nextCursor` of the page before: the public ID of its last download',
                required: false,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The downloads',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        'data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: DownloadResource::class)),
                        'meta' => new OA\Schema(
                            type: 'object',
                            properties: [
                                'nextCursor' => new OA\Schema(
                                    description: 'Continues the list; null on the last page and for a whole list',
                                    type: 'string',
                                    nullable: true,
                                    minLength: PublicId::LENGTH,
                                    maxLength: PublicId::LENGTH,
                                    pattern: PublicId::SCHEMA_PATTERN,
                                ),
                                'undelivered' => new OA\Schema(description: 'How many downloads `list=undelivered` has for the same device, whichever list this is', type: 'integer', minimum: 0),
                            ],
                            required: ['nextCursor', 'undelivered'],
                        ),
                    ],
                    required: ['data', 'meta'],
                )),
            ),
            new OA\Response(response: '400', description: 'A parameter is not of its form', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: '`cursor` names none of the caller\'s downloads; they may have forgotten its device since', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/api/downloads', name: 'download_list', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $page = $this->listing->list(
            Uuid::fromString($user->getId()),
            QueryParameters::optionalPublicId($request->query, 'device'),
            QueryParameters::optionalChoice($request->query, 'list', DownloadListing::GROUPS),
            $request->query->has('limit') ? QueryParameters::integer($request->query, 'limit', DownloadListing::MAXIMUM_LIMIT, 1, DownloadListing::MAXIMUM_LIMIT) : null,
            QueryParameters::optionalPublicId($request->query, 'cursor'),
        );

        return $this->own(DownloadResource::collection($page->downloads), meta: ['nextCursor' => $page->nextCursor?->toString(), 'undelivered' => $page->undelivered]);
    }

    #[OA\Operation\Get(
        path: '/api/downloads/{download}',
        summary: 'Read one of the caller\'s downloads',
        parameters: [new OA\Parameter(
            name: 'download',
            in: 'path',
            required: true,
            schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        )],
        responses: [
            new OA\Response(response: '200', description: 'The download', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadResource::class)], required: ['data']))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The caller has no download with that ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/api/downloads/{download}', name: 'download_show', requirements: ['download' => PublicId::PATTERN], methods: ['GET'])]
    public function show(string $download, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $view = $this->listing->show(Uuid::fromString($user->getId()), PublicId::fromString($download));

        return $view === null ? $this->notFound() : $this->own(DownloadResource::from($view));
    }

    #[OA\Operation\Delete(
        path: '/api/downloads/{download}',
        summary: 'Delete one of the caller\'s downloads from the server',
        description: 'Cancels a download that is queued, preparing or paused, and stops its media worker; cancels a `ready` or `fetched` one, which frees the server\'s copy of its file. Either way it ends `cancelled` with `reason` `member`, and the storage it held admits the downloads waiting for storage. A file already on a device stays there. A download that had already ended is answered as it stands.',
        parameters: [new OA\Parameter(
            name: 'download',
            in: 'path',
            required: true,
            schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        )],
        responses: [
            new OA\Response(response: '200', description: 'The download, cancelled or as it ended', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadResource::class)], required: ['data']))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The caller has no download with that ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/api/downloads/{download}', name: 'download_delete', requirements: ['download' => PublicId::PATTERN], methods: ['DELETE'])]
    public function delete(string $download, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $cancelled = $this->dispatch(new CancelDownloadCommand(Uuid::fromString($user->getId()), PublicId::fromString($download)));

        return $cancelled instanceof DownloadView
            ? $this->own(DownloadResource::from($cancelled))
            : $this->notFound();
    }

    #[OA\Operation\Post(
        path: '/api/downloads/{download}/retry',
        summary: 'Retry one of the caller\'s failed downloads',
        description: 'Queues a failed download again at the back of the queue, within the caller\'s limit of downloads at once and the storage limit, after the same eligibility checks as a new download. While the source is the file the download was pinned to, the same download is queued and resumes from the work it kept (200). A source that changed since gets a new download of the same selection to the same device, pinned to the file as it is now (201), when the choices still offer it to the device as the failed download\'s request described it; a repeated retry answers that download (200).',
        parameters: [new OA\Parameter(
            name: 'download',
            in: 'path',
            required: true,
            schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        )],
        responses: [
            new OA\Response(response: '200', description: 'The download, queued again, or the new download an earlier retry created', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadResource::class)], required: ['data']))),
            new OA\Response(
                response: '201',
                description: 'A new download of the changed source; `Location` names its route',
                headers: [new OA\Header(header: 'Location', schema: new OA\Schema(type: 'string'))],
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadResource::class)], required: ['data'])),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '403',
                description: 'The caller may no longer download the video: `error.details.reason` is `guest_account`, `account_disabled`, `downloads_disabled` or `media_unavailable`, when the caller\'s own libraries no longer hold it',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '404', description: 'The caller has no download with that ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '409',
                description: 'The download did not fail (`error.details.reason` `not_retryable`), its video or file is gone (`source_unavailable`), its changed source lacks a track it chose (`source_changed`) or the choices no longer offer the selection (the choice\'s reason, or `rate_too_low`), or the caller has as many downloads queued, preparing or paused as their limit allows (`active_limit`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/downloads/{download}/retry', name: 'download_retry', requirements: ['download' => PublicId::PATTERN], methods: ['POST'])]
    public function retry(string $download, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $answer = $this->dispatch(new RetryDownloadCommand(Uuid::fromString($user->getId()), PublicId::fromString($download)));

        return match (true) {
            $answer === null => $this->notFound(),
            $answer instanceof DownloadRefusal => $this->refused($answer),
            $answer instanceof DownloadChoiceReason => $this->notOffered($answer, Response::HTTP_CONFLICT),
            $answer instanceof RequestedDownload => $this->requested($answer),
            default => throw new LogicException('A retry answers a download or a refusal.'),
        };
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
            return $this->refused($choices);
        }

        return $this->own(DownloadChoicesResource::from($choices));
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
            new OA\Response(response: '400', description: 'A capability name is not canonical, a conversion misses a field, names a rate outside its mode\'s range or a track twice, or the selection names a resolution, codec or track the video does not have, an image subtitle as a soft track, or no audio track of a video with audio', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '403',
                description: 'The caller never downloads: a guest account (`error.details.reason` `guest_account`), a disabled one (`account_disabled`) or one whose download permission is off (`downloads_disabled`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '404', description: 'The caller\'s own libraries do not hold the video, or its file cannot be read', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '422',
                description: 'The request is invalid, or the choices do not offer the selection: `error.details.reason` is the choice\'s reason, or `rate_too_low` when its audio tracks alone take the bitrate or the size',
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
            $answer instanceof DownloadRefusal => $this->refused($answer),
            $answer instanceof DownloadChoiceReason => $this->notOffered($answer, Response::HTTP_UNPROCESSABLE_ENTITY),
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

        return $answer === null ? $this->notFound() : $this->own(DownloadEstimateResource::from($answer));
    }

    private function refused(DownloadRefusal $refusal): JsonResponse
    {
        return $this->errorResponse($this->trans('errors.forbidden.default'), Response::HTTP_FORBIDDEN, ['reason' => $refusal->value]);
    }

    private function notOffered(DownloadChoiceReason $reason, int $status): JsonResponse
    {
        $message = $status === Response::HTTP_CONFLICT ? 'errors.client_error.default' : 'errors.validation.failed';

        return $this->errorResponse($this->trans($message), $status, ['reason' => $reason->value]);
    }

    private function requested(RequestedDownload $requested): JsonResponse
    {
        $resource = DownloadResource::from($this->listing->view($requested->download));

        return $requested->created
            ? $this->own($resource, Response::HTTP_CREATED, '/api/downloads/' . $requested->download->getPublicId()->toString())
            : $this->own($resource);
    }

    private function estimateResponse(DownloadEstimateAnswer $answer): JsonResponse
    {
        $resource = DownloadEstimateResource::from($answer);

        return $answer->pending()
            ? $this->own($resource, Response::HTTP_ACCEPTED, $answer->estimate === null ? null : '/api/downloads/estimates/' . $answer->estimate->toString())
            : $this->own($resource);
    }
}
