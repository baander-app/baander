<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use App\Transcode\Application\Service\DiscMenuSessions;
use App\Transcode\Interface\Request\CreateDiscMenuRequest;
use App\Transcode\Interface\Request\DiscMenuInputRequest;
use App\Transcode\Interface\Resource\DiscMenuSessionResource;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * A member's private disc menu sessions. Every route answers only the session's owner; another
 * member's session is not found.
 */
#[OA\Tag(name: 'Disc menus', description: 'Authored DVD and Blu-ray menu sessions in the web player')]
#[Route('/api/disc-menus', name: 'disc_menu_')]
final class DiscMenuController
{
    use ApiResponsesTrait;

    /** Presentation sequences and overlay revisions are positive and fit a PostgreSQL integer. */
    private const string NUMBER = '[1-9][0-9]{0,8}';

    public function __construct(private readonly DiscMenuSessions $sessions)
    {
    }

    #[OA\Operation\Post(
        summary: 'Open the disc menu of a disc title',
        description: 'Closes the member\'s other open disc menu sessions. A media worker then prepares the menu; poll the session until it shows one.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: CreateDiscMenuRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'The session, preparing',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: ['data' => new OA\Schema(ref: DiscMenuSessionResource::class)],
                    required: ['data'],
                )),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '404',
                description: 'The video is unknown or the member may not play it',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '409',
                description: 'The video does not come from a disc backup with a menu (`error.details.reason` is `disc_menu_unavailable`), or menus of its disc format are not supported (`disc_menu_unsupported`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('', name: 'create', methods: ['POST'])]
    public function create(#[MapRequestPayload] CreateDiscMenuRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessions->open(self::owner($user), PublicId::fromString($payload->videoPublicId));

        return $this->successResponse(DiscMenuSessionResource::from($session), Response::HTTP_CREATED);
    }

    #[OA\Operation\Get(
        summary: 'Read a disc menu session',
        description: 'Polling keeps the session alive; a session nobody reads for a while fails.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'The session',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: ['data' => new OA\Schema(ref: DiscMenuSessionResource::class)],
                    required: ['data'],
                )),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'No such session of the member', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{id}', name: 'show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(string $id, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->successResponse(DiscMenuSessionResource::from($this->sessions->read(Uuid::fromString($id), self::owner($user))));
    }

    #[OA\Operation\Post(
        summary: 'Send an input to a disc menu',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: DiscMenuInputRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '202',
                description: 'The input is queued for the menu; the session as it was when it arrived',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: ['data' => new OA\Schema(ref: DiscMenuSessionResource::class)],
                    required: ['data'],
                )),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'No such session of the member', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '409',
                description: 'The session is not showing a menu (`error.details.reason` is `disc_menu_not_in_menu`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/{id}/input', name: 'input', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function input(string $id, #[MapRequestPayload] DiscMenuInputRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessions->input(Uuid::fromString($id), self::owner($user), $payload->control());

        return $this->successResponse(DiscMenuSessionResource::from($session), Response::HTTP_ACCEPTED);
    }

    #[OA\Operation\Get(
        summary: 'Get a presentation video of a disc menu session',
        responses: [
            new OA\Response(response: '200', description: 'MP4 video of the presentation', content: new OA\MediaType(mediaType: 'video/mp4')),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '404',
                description: 'No such session of the member, or the presentation is not ready',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/{id}/presentations/{sequence}', name: 'presentation', requirements: ['id' => Requirement::UUID, 'sequence' => self::NUMBER], methods: ['GET'])]
    public function presentation(string $id, int $sequence, #[CurrentUser] AuthenticatedUserIdentityInterface $user): BinaryFileResponse
    {
        return self::file($this->sessions->presentationPath(Uuid::fromString($id), self::owner($user), $sequence), 'video/mp4');
    }

    #[OA\Operation\Get(
        summary: 'Get an overlay image of a disc menu session',
        responses: [
            new OA\Response(response: '200', description: 'RGBA PNG of the overlay revision', content: new OA\MediaType(mediaType: 'image/png')),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '404',
                description: 'No such session of the member, or the overlay is not ready',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/{id}/overlays/{revision}', name: 'overlay', requirements: ['id' => Requirement::UUID, 'revision' => self::NUMBER], methods: ['GET'])]
    public function overlay(string $id, int $revision, #[CurrentUser] AuthenticatedUserIdentityInterface $user): BinaryFileResponse
    {
        return self::file($this->sessions->overlayPath(Uuid::fromString($id), self::owner($user), $revision), 'image/png');
    }

    #[OA\Operation\Delete(
        summary: 'Close a disc menu session',
        description: 'Closing a final, unknown or another member\'s session changes nothing.',
        responses: [
            new OA\Response(response: '204', description: 'Closed'),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{id}', name: 'close', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
    public function close(string $id, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $this->sessions->close(Uuid::fromString($id), self::owner($user));

        return $this->noContent();
    }

    private static function owner(AuthenticatedUserIdentityInterface $user): Uuid
    {
        return Uuid::fromString($user->getId());
    }

    private static function file(string $path, string $contentType): BinaryFileResponse
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new NotFoundHttpException('The disc menu file is not ready.');
        }

        return new BinaryFileResponse($path, Response::HTTP_OK, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, no-store',
        ], false);
    }
}
