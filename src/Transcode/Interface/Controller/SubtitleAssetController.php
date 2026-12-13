<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Controller;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\DTO\ApiError;
use App\Transcode\Application\Port\SubtitleAssetDeliveryPort;
use App\Transcode\Interface\Security\SignedStreamRequest;
use App\Transcode\Interface\Resource\SubtitleAssetGrantResource;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/videos/{videoPublicId}/subtitle-assets/{key}', requirements: [
    'videoPublicId' => PublicId::PATTERN,
    'key' => '(?:s[0-9]+|x[a-f0-9]{32}|f[0-9]+)',
])]
final readonly class SubtitleAssetController
{
    public function __construct(
        private SubtitleAssetDeliveryPort $assets,
        private SignedStreamRequest $signedRequest,
        private Security $security,
    ) {}

    #[OA\Operation\Post(
        summary: 'Sign a selected subtitle or font asset',
        parameters: [
            new OA\Parameter(
                name: 'party',
                in: 'query',
                required: false,
                description: 'Public ID of the party this playback follows. Once the member\'s own libraries show no asset, the party\'s playback grant opens the video\'s libraries while the member is a live member of it and the video is its current item or waits in its queue; the signed URL names the party inside its signature',
                schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Asset grant', content: new OA\MediaType\Json(schema: new OA\Schema(ref: SubtitleAssetGrantResource::class))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '404', description: 'Asset is unavailable in this member’s libraries'),
        ],
    )]
    #[Route('/sign', name: 'subtitle_asset_sign', methods: ['POST'])]
    public function sign(string $videoPublicId, string $key, Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        if ($user === null || !method_exists($user, 'getId')) {
            throw new AccessDeniedHttpException('Authentication is required.');
        }
        $party = $request->query->all()['party'] ?? null;
        try {
            $party = $party === null ? null : PublicId::fromString(is_string($party) ? $party : '');
        } catch (\InvalidArgumentException) {
            throw new BadRequestHttpException('Invalid party.');
        }
        return new JsonResponse(SubtitleAssetGrantResource::fromGrant($this->assets->sign(PublicId::fromString($videoPublicId), Uuid::fromString($user->getId()), $key, $party)), headers: ['Cache-Control' => 'no-store']);
    }

    #[OA\Operation\Get(
        summary: 'Read a signed subtitle or font asset',
        parameters: [
            new OA\Parameter(name: 'principal', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'revision', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'format', in: 'query', required: true, schema: new OA\Schema(type: 'string', enum: ['vtt', 'ass', 'font'])),
            new OA\Parameter(name: 'party', in: 'query', required: false, description: 'The party a signed URL names, inside its signature', schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'sig', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'exp', in: 'query', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Subtitle or font bytes', content: [
                new OA\MediaType(mediaType: 'text/vtt'),
                new OA\MediaType(mediaType: 'text/x-ssa'),
                new OA\MediaType(mediaType: 'font/ttf'),
                new OA\MediaType(mediaType: 'font/otf'),
            ]),
            new OA\Response(response: '403', description: 'Invalid or expired signature'),
            new OA\Response(response: '404', description: 'Asset or placement has changed'),
            new OA\Response(response: '503', description: 'Preparation pending', headers: [new OA\Header(header: 'Retry-After', schema: new OA\Schema(type: 'integer', example: 1))], content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('', name: 'subtitle_asset_file', methods: ['GET'])]
    public function file(string $videoPublicId, string $key, Request $request): Response
    {
        $this->signedRequest->validate($request);
        try {
            $principal = Uuid::fromString($request->query->getString('principal'));
        } catch (\InvalidArgumentException) {
            throw new BadRequestHttpException('Invalid asset principal.');
        }
        $file = $this->assets->file(
            PublicId::fromString($videoPublicId),
            $principal,
            $key,
            $request->query->getString('revision'),
            $request->query->getString('format'),
            $this->signedRequest->party($request),
        );
        if ($file === null) {
            return new JsonResponse(new ApiError('Subtitle preparation is in progress.', 503, ['reason' => 'subtitle_preparation_pending'])->toArray(), 503, ['Retry-After' => '1', 'Cache-Control' => 'no-store']);
        }
        return new BinaryFileResponse($file['path'], 200, [
            'Content-Type' => $file['mimeType'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], false);
    }
}
