<?php

declare(strict_types=1);

namespace App\Reading\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Reading\Application\Port\IssueDownloadPermissionInterface;
use App\Reading\Application\Service\IssuePages;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\Http\LibraryFileResponse;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Reading', description: 'Magazines, newspapers and other publications, and where the member stands in them')]
final readonly class IssueFileController
{
    use ApiResponsesTrait;

    public function __construct(
        private IssuePages $pages,
        private IssueDownloadPermissionInterface $permission,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/reading/issues/{publicId}/file',
        operationId: 'readingIssueFile',
        summary: 'Save the original file of an issue',
        description: 'Supports byte ranges. The attachment names no file; `fileType` of the issue is the extension for its name, and `canDownload` of the issue says whether the member may save it.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The whole file',
                content: [
                    new OA\MediaType(mediaType: 'application/pdf', schema: new OA\Schema(type: 'string', format: 'binary')),
                    new OA\MediaType(mediaType: 'application/vnd.comicbook+zip', schema: new OA\Schema(type: 'string', format: 'binary')),
                    new OA\MediaType(mediaType: 'application/vnd.comicbook-rar', schema: new OA\Schema(type: 'string', format: 'binary')),
                    new OA\MediaType(mediaType: 'application/x-cb7', schema: new OA\Schema(type: 'string', format: 'binary')),
                    new OA\MediaType(mediaType: 'application/x-cbt', schema: new OA\Schema(type: 'string', format: 'binary')),
                ],
            ),
            new OA\Response(response: '206', description: 'The requested bytes'),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'The member is a guest or may not download',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Issue not found, or its file is not available now',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/issues/{publicId}/file', name: 'reading_issue_file', requirements: ['publicId' => PublicId::PATTERN], methods: ['GET'])]
    public function __invoke(string $publicId): Response
    {
        $original = $this->pages->original(PublicId::fromString($publicId), $this->scopes->current());
        $member = $this->security->getUser();
        if (!$member instanceof AuthenticatedUserIdentityInterface || !$this->permission->allows(Uuid::fromString($member->getId()))) {
            return $this->forbidden($this->trans('errors.download_not_allowed', domain: 'reading'));
        }
        $file = LibraryFileResponse::open($original->path);
        if ($file === null) {
            return $this->notFound();
        }
        $file->headers->set('Content-Type', $original->type->mediaType());
        $file->headers->set('Cache-Control', 'private, no-store');
        // The disposition names no file because Symfony refuses a non-ASCII or `%` fallback name.
        $file->headers->set('Content-Disposition', ResponseHeaderBag::DISPOSITION_ATTACHMENT);
        $file->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $file;
    }
}
