<?php

declare(strict_types=1);

namespace App\Download\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\Service\DownloadChoices;
use App\Download\Interface\Request\DownloadChoicesRequest;
use App\Download\Interface\Resource\DownloadChoicesResource;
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

    public function __construct(private DownloadChoices $choices)
    {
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
}
