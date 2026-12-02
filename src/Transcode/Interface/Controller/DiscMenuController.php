<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use App\Transcode\Application\Service\DiscMenuSessions;
use App\Transcode\Interface\Request\CreateDiscMenuRequest;
use App\Transcode\Interface\Request\DiscMenuInputRequest;
use App\Transcode\Interface\Resource\DiscMenuSessionResource;
use InvalidArgumentException;
use OpenApi\Spec as OA;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\SwooleBinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * A member's private disc menu sessions, one per player. Every route on a session answers only
 * its owner through the playback client that opened it, named by the `requestId` query
 * parameter; another member's or another player's session is not found.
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
        description: 'Closes the other open disc menu session of the same player. A media worker then prepares the menu; read the session, or watch it on the WebSocket with `disc_menu.watch`, until it shows one.',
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
                description: 'The video does not come from a disc backup with a menu (`error.details.reason` is `disc_menu_unavailable`), or this server encodes no video, which a menu needs (`disc_menu_unsupported`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('', name: 'create', methods: ['POST'])]
    public function create(#[MapRequestPayload] CreateDiscMenuRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessions->open(
            self::owner($user),
            Uuid::fromString($payload->requestId),
            PublicId::fromString($payload->videoPublicId),
        );

        return $this->successResponse(DiscMenuSessionResource::from($session), Response::HTTP_CREATED);
    }

    #[OA\Operation\Get(
        summary: 'Read a disc menu session',
        description: 'A read keeps the session alive; a session nobody reads or watches for a while fails.',
        parameters: [
            new OA\Parameter(
                name: 'requestId',
                in: 'query',
                description: 'Playback client session identifier of the player that opened the session',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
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
            new OA\Response(response: '404', description: 'No such session of the player', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'The playback client identifier is missing or invalid', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{id}', name: 'show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(string $id, Request $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessions->read(Uuid::fromString($id), self::owner($user), self::client($request));

        return $this->successResponse(DiscMenuSessionResource::from($session));
    }

    #[OA\Operation\Post(
        summary: 'Send an input to a disc menu',
        parameters: [
            new OA\Parameter(
                name: 'requestId',
                in: 'query',
                description: 'Playback client session identifier of the player that opened the session',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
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
            new OA\Response(response: '404', description: 'No such session of the player', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '409',
                description: 'The session is not showing a menu for a menu input (`error.details.reason` is `disc_menu_not_in_menu`), or not playing a title for kind `ended` (`disc_menu_not_in_title`). A menu call is taken during a menu and during title playback.',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/{id}/input', name: 'input', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function input(
        string $id,
        Request $request,
        #[MapRequestPayload] DiscMenuInputRequest $payload,
        #[CurrentUser] AuthenticatedUserIdentityInterface $user,
    ): JsonResponse {
        $session = $this->sessions->input(Uuid::fromString($id), self::owner($user), self::client($request), $payload->control());

        return $this->successResponse(DiscMenuSessionResource::from($session), Response::HTTP_ACCEPTED);
    }

    #[OA\Operation\Get(
        summary: 'Get a presentation video of a disc menu session',
        parameters: [
            new OA\Parameter(
                name: 'requestId',
                in: 'query',
                description: 'Playback client session identifier of the player that opened the session',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'MP4 video of the presentation', content: new OA\MediaType(mediaType: 'video/mp4')),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '404',
                description: 'No such session of the player, or the presentation is not ready',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '422', description: 'The playback client identifier is missing or invalid', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{id}/presentations/{sequence}', name: 'presentation', requirements: ['id' => Requirement::UUID, 'sequence' => self::NUMBER], methods: ['GET'])]
    public function presentation(string $id, int $sequence, Request $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): SwooleBinaryFileResponse
    {
        $path = $this->sessions->presentationPath(Uuid::fromString($id), self::owner($user), self::client($request), $sequence);

        return self::file($path, 'video/mp4');
    }

    #[OA\Operation\Get(
        summary: 'Get an overlay image of a disc menu session',
        parameters: [
            new OA\Parameter(
                name: 'requestId',
                in: 'query',
                description: 'Playback client session identifier of the player that opened the session',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'RGBA PNG of the overlay revision', content: new OA\MediaType(mediaType: 'image/png')),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '404',
                description: 'No such session of the player, or the overlay is not ready',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '422', description: 'The playback client identifier is missing or invalid', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{id}/overlays/{revision}', name: 'overlay', requirements: ['id' => Requirement::UUID, 'revision' => self::NUMBER], methods: ['GET'])]
    public function overlay(string $id, int $revision, Request $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): SwooleBinaryFileResponse
    {
        $path = $this->sessions->overlayPath(Uuid::fromString($id), self::owner($user), self::client($request), $revision);

        return self::file($path, 'image/png');
    }

    #[OA\Operation\Get(
        summary: 'Get the activated-button image of a disc menu overlay',
        description: 'The overlay revision with its selected button drawn in the colours the disc shows while that button is activated. Only an overlay whose `actionUrl` is set has one.',
        parameters: [
            new OA\Parameter(
                name: 'requestId',
                in: 'query',
                description: 'Playback client session identifier of the player that opened the session',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'RGBA PNG of the activated overlay revision', content: new OA\MediaType(mediaType: 'image/png')),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '404',
                description: 'No such session of the player, or the overlay has no activated image',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '422', description: 'The playback client identifier is missing or invalid', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{id}/overlays/{revision}/action', name: 'overlay_action', requirements: ['id' => Requirement::UUID, 'revision' => self::NUMBER], methods: ['GET'])]
    public function overlayAction(string $id, int $revision, Request $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): SwooleBinaryFileResponse
    {
        $path = $this->sessions->overlayPath(Uuid::fromString($id), self::owner($user), self::client($request), $revision, action: true);

        return self::file($path, 'image/png');
    }

    #[OA\Operation\Delete(
        summary: 'Close a disc menu session',
        description: 'Closing a final, unknown or another player\'s session changes nothing.',
        parameters: [
            new OA\Parameter(
                name: 'requestId',
                in: 'query',
                description: 'Playback client session identifier of the player that opened the session',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'Closed'),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'The playback client identifier is missing or invalid', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{id}', name: 'close', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
    public function close(string $id, Request $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $this->sessions->close(Uuid::fromString($id), self::owner($user), self::client($request));

        return $this->noContent();
    }

    private static function owner(AuthenticatedUserIdentityInterface $user): Uuid
    {
        return Uuid::fromString($user->getId());
    }

    /** @throws InvalidInputException when the request names no valid playback client */
    private static function client(Request $request): Uuid
    {
        try {
            return Uuid::fromString($request->query->getString('requestId'));
        } catch (InvalidArgumentException) {
            throw new InvalidInputException('The playback client identifier is invalid.', [
                'requestId' => ['Give the playback client identifier that opened the session.'],
            ]);
        }
    }

    /** The Swoole response hands the server's sendfile transport only the bytes a range selects. */
    private static function file(string $path, string $contentType): SwooleBinaryFileResponse
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new NotFoundHttpException('The disc menu file is not ready.');
        }

        return new SwooleBinaryFileResponse($path, Response::HTTP_OK, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, no-store',
        ], false);
    }
}
