<?php

declare(strict_types=1);

namespace App\Download\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Download\Application\Command\ConfirmDownloadFetchCommand;
use App\Download\Application\DTO\DownloadView;
use App\Download\Application\DTO\FetchRefusal;
use App\Download\Application\DTO\TransferFile;
use App\Download\Application\DTO\TransferRefusal;
use App\Download\Application\Service\DownloadTransfer;
use App\Download\Interface\Request\DownloadFetchedRequest;
use App\Download\Interface\Resource\DownloadResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\Http\LibraryFileResponse;
use LogicException;
use OpenApi\Spec as OA;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\SwooleBinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Downloads', description: 'Offline downloads of movies, episodes and disc titles')]
final readonly class DownloadTransferController
{
    use DownloadResponsesTrait;

    public function __construct(
        private DownloadTransfer $transfer,
        private MessageBusInterface $commandBus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/downloads/{download}/file',
        summary: 'Fetch a prepared download\'s file',
        description: 'Serves the file at a download\'s `transferUrl`, which needs no authorization header. Each request checks the token, that the session which read the download still lives, the download\'s state, and that the member may still download the video; an Original also checks that its library file is the one its checksum was taken of. The response supports byte ranges and `If-Range`, carries a strong `ETag` from the file\'s SHA-256, `Last-Modified` from when the download became ready, `Repr-Digest` and an attachment name, and is never cached. `HEAD` answers the same headers without the body.',
        security: [],
        parameters: [
            new OA\Parameter(name: 'download', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'chain', in: 'query', required: true, description: 'The session the transfer URL was issued to', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'token', in: 'query', required: true, description: 'The download\'s transfer capability', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'Range', in: 'header', required: false, description: 'One byte range, such as `bytes=1048576-`', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'If-Range', in: 'header', required: false, description: 'The `ETag` of the file a resumed transfer started; another answers the whole file', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: '200', description: 'The whole file', content: new OA\MediaType(mediaType: 'application/octet-stream', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: '206', description: 'The requested range of the file', content: new OA\MediaType(mediaType: 'application/octet-stream', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: '403', description: 'The token is not the one of this download and session, the session that read the download ended, or the member may no longer download the video; reading the download again gives a working URL while the member may', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'An Original\'s library file changed since its checksum was taken (`error.details.reason` `source_changed`)', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '410', description: 'The server no longer keeps the file: the download expired, was released or cancelled', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '416', description: 'The range lies outside the file'),
        ],
    )]
    #[Route('/api/downloads/{download}/file', name: 'download_transfer', requirements: ['download' => PublicId::PATTERN], methods: ['GET', 'HEAD'])]
    public function file(string $download, Request $request): Response
    {
        $query = $request->query->all();
        $chain = $query['chain'] ?? null;
        $token = $query['token'] ?? null;
        $answer = is_string($chain) && is_string($token)
            ? $this->transfer->file(PublicId::fromString($download), $chain, $token)
            : TransferRefusal::Forbidden;
        $response = $answer instanceof TransferFile ? self::open($answer) : null;

        return match (true) {
            $answer instanceof TransferFile && $response !== null => self::describe($response, $answer),
            $answer === TransferRefusal::SourceChanged => $this->errorResponse('The library file changed since the download was prepared.', Response::HTTP_CONFLICT, ['reason' => 'source_changed']),
            $answer === TransferRefusal::Forbidden => $this->errorResponse($this->trans('errors.forbidden.default'), Response::HTTP_FORBIDDEN),
            default => $this->errorResponse('The server no longer keeps the download\'s file.', Response::HTTP_GONE),
        };
    }

    #[OA\Operation\Post(
        path: '/api/downloads/{download}/fetched',
        summary: 'Confirm that a device holds a download\'s file',
        description: 'Confirms the fetch with the SHA-256 of the file the device holds. The download becomes `fetched`, and the server removes its file once the grace period (`download.grace_hours`) after this confirmation ended; within it the same `transferUrl` fetches the file again. A repeat answers the download as it stands and keeps the grace period the first confirmation started.',
        parameters: [new OA\Parameter(name: 'download', in: 'path', required: true, schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN))],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: DownloadFetchedRequest::class))),
        responses: [
            new OA\Response(response: '200', description: 'The download, fetched', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: DownloadResource::class)], required: ['data']))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The caller has no download with that ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'The download\'s file is not prepared: it is queued, preparing, paused or failed (`error.details.reason` `not_ready`)', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '410', description: 'The server no longer keeps the file: the download was cancelled, released or expired', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'The request is invalid, or the device\'s file has another checksum (`error.details.reason` `checksum_mismatch`); the download stays as it was', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/api/downloads/{download}/fetched', name: 'download_fetched', requirements: ['download' => PublicId::PATTERN], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function fetched(string $download, #[MapRequestPayload] DownloadFetchedRequest $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $answer = $this->dispatch(new ConfirmDownloadFetchCommand(Uuid::fromString($user->getId()), PublicId::fromString($download), $request->sha256));

        return match (true) {
            $answer === null => $this->notFound(),
            $answer instanceof DownloadView => $this->own(DownloadResource::from($answer)),
            $answer === FetchRefusal::ChecksumMismatch => $this->errorResponse('The device\'s file has another checksum.', Response::HTTP_UNPROCESSABLE_ENTITY, ['reason' => 'checksum_mismatch']),
            $answer === FetchRefusal::NotReady => $this->errorResponse('The download\'s file is not prepared.', Response::HTTP_CONFLICT, ['reason' => 'not_ready']),
            $answer === FetchRefusal::Gone => $this->errorResponse('The server no longer keeps the download\'s file.', Response::HTTP_GONE),
            default => throw new LogicException('A fetch confirmation answers the download or why it was not confirmed.'),
        };
    }

    private static function open(TransferFile $file): ?SwooleBinaryFileResponse
    {
        return match (true) {
            $file->original => LibraryFileResponse::open($file->path),
            is_file($file->path) && is_readable($file->path) => new SwooleBinaryFileResponse($file->path),
            default => null,
        };
    }

    private static function describe(SwooleBinaryFileResponse $response, TransferFile $file): Response
    {
        // Set before prepare(), which reads them for If-Range; a strong validator lets a resumed
        // transfer keep the bytes it has.
        $response->setEtag($file->sha256);
        $response->setLastModified($file->readyAt);
        $response->headers->set('Content-Type', $file->contentType);
        $response->headers->set('Cache-Control', 'private, no-store');
        $digest = base64_encode((string) hex2bin($file->sha256));
        $response->headers->set('Repr-Digest', sprintf('sha-256=:%s:', $digest));
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file->fileName, $file->asciiFileName));
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $response;
    }
}
