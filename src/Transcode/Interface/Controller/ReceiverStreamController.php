<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Controller;

use App\Session\Application\Port\ReceiverPlaybackGrantInterface;
use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\DTO\TranscodeRenditionSet;
use App\Transcode\Application\Exception\SubtitleAssetPending;
use App\Transcode\Application\Port\TranscodePublicViewInterface;
use App\Transcode\Application\Port\TranscodeStreamingPortInterface;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Stream', description: 'HLS streaming endpoints')]
#[Route('/api/receiver/transcode', name: 'receiver_', requirements: [
    'videoId' => PublicId::PATTERN,
    'jobPublicId' => PublicId::PATTERN,
    'language' => '(?:s[0-9]+|x[a-f0-9]{32})',
    'segment' => 'full',
])]
final readonly class ReceiverStreamController
{
    public function __construct(
        private ReceiverPlaybackGrantInterface $grants,
        private TranscodeStreamingPortInterface $streaming,
        private TranscodePublicViewInterface $publicView,
    ) {}

    #[OA\Operation\Get(
        path: '/api/receiver/transcode/{videoId}/master.m3u8',
        summary: 'Get a granted receiver HLS master playlist',
        responses: [new OA\Response(response: '200', description: 'HLS master manifest')],
    )]
    #[Route('/{videoId}/master.m3u8', name: 'master_manifest', methods: ['GET'])]
    public function masterManifest(string $videoId, Request $request): Response
    {
        $grant = $this->videoGrant($request);
        $token = $request->query->getString('token');
        if ($grant === null || $grant['media_public_id'] !== $videoId || !$this->isHls($grant)) {
            return $this->notFound();
        }
        $delivery = $grant['delivery'];
        $renditionSet = is_string($delivery['renditionSet'] ?? null) ? $delivery['renditionSet'] : '';
        if ($renditionSet === '') {
            return new StreamedResponse(static fn() => print '', Response::HTTP_SERVICE_UNAVAILABLE, [
                'Content-Type' => 'application/vnd.apple.mpegurl',
                'Retry-After' => '2',
                'Cache-Control' => 'no-store',
            ]);
        }
        try {
            $renditions = TranscodeRenditionSet::parse($renditionSet);
            $video = $this->publicView->videoId(PublicId::fromString($videoId));
            if ($video === null) {
                return $this->notFound();
            }
            $manifest = $this->streaming->getMasterManifest($video, $renditions, time(), self::receiver($token));
        } catch (\InvalidArgumentException) {
            return $this->notFound();
        }

        return $this->manifestResponse($manifest);
    }

    #[OA\Operation\Get(
        path: '/api/receiver/transcode/{jobPublicId}/tracks/{track}/media.m3u8',
        summary: 'Get a granted receiver HLS media playlist',
        responses: [new OA\Response(response: '200', description: 'HLS media manifest')],
    )]
    #[Route('/{jobPublicId}/tracks/{track}/media.m3u8', name: 'media_manifest', requirements: ['track' => 'video|audio'], methods: ['GET'])]
    public function mediaManifest(string $jobPublicId, MediaTrack $track, Request $request): Response
    {
        $generation = $request->query->getInt('generation');
        $grant = $this->jobGrant($request, $jobPublicId, $generation);
        if ($grant === null) {
            return $this->notFound();
        }
        $manifest = $this->streaming->getMediaManifest(
            PublicId::fromString($jobPublicId),
            $track,
            $generation,
            time(),
            self::receiver($request->query->getString('token')),
        );

        return $this->manifestResponse($manifest);
    }

    #[OA\Operation\Get(
        path: '/api/receiver/transcode/{jobPublicId}/tracks/{track}/init.mp4',
        summary: 'Get a granted receiver initialization segment',
        responses: [new OA\Response(response: '200', description: 'fMP4 init segment')],
    )]
    #[Route('/{jobPublicId}/tracks/{track}/init.mp4', name: 'init_segment', requirements: ['track' => 'video|audio'], methods: ['GET'])]
    public function initSegment(string $jobPublicId, MediaTrack $track, Request $request): Response
    {
        $generation = $request->query->getInt('generation');
        if ($this->jobGrant($request, $jobPublicId, $generation) === null) {
            return $this->notFound();
        }
        $path = $this->streaming->getInitSegmentPath(PublicId::fromString($jobPublicId), $track, $generation);
        if ($path === null) {
            return $this->notFound();
        }

        return $this->streamFile($path, $track === MediaTrack::Video ? 'video/mp4' : 'audio/mp4');
    }

    #[OA\Operation\Get(
        path: '/api/receiver/transcode/{jobPublicId}/tracks/{track}/segment.m4s',
        summary: 'Get a granted receiver media segment',
        responses: [new OA\Response(response: '200', description: 'fMP4 media segment')],
    )]
    #[Route('/{jobPublicId}/tracks/{track}/segment.m4s', name: 'segment', requirements: ['track' => 'video|audio'], methods: ['GET'])]
    public function segment(string $jobPublicId, MediaTrack $track, Request $request): Response
    {
        $index = $request->query->getInt('index', -1);
        $generation = $request->query->getInt('generation');
        if ($index < 0 || $this->jobGrant($request, $jobPublicId, $generation) === null) {
            return $index < 0 ? new JsonResponse(['error' => 'Missing or invalid index parameter'], Response::HTTP_BAD_REQUEST) : $this->notFound();
        }
        $resolved = $this->streaming->resolveSegmentAvailability(PublicId::fromString($jobPublicId), $track, $index, $generation);
        if ($resolved === null) {
            return $this->notFound();
        }
        if (!is_file($resolved['path'])) {
            return new StreamedResponse(
                static fn() => print '',
                Response::HTTP_SERVICE_UNAVAILABLE,
                [
                    'Content-Type' => $track === MediaTrack::Video ? 'video/mp4' : 'audio/mp4',
                    'Retry-After' => '2',
                    'Cache-Control' => 'no-store',
                ],
            );
        }

        return $this->streamFile($resolved['path'], $track === MediaTrack::Video ? 'video/mp4' : 'audio/mp4');
    }

    #[OA\Operation\Get(
        path: '/api/receiver/transcode/{jobPublicId}/subtitles/{language}/media.m3u8',
        summary: 'Get a granted receiver subtitle playlist',
        responses: [new OA\Response(response: '200', description: 'WebVTT playlist')],
    )]
    #[Route('/{jobPublicId}/subtitles/{language}/media.m3u8', name: 'subtitle_manifest', methods: ['GET'])]
    public function subtitleManifest(string $jobPublicId, string $language, Request $request): Response
    {
        $generation = $request->query->getInt('generation');
        if ($this->jobGrant($request, $jobPublicId, $generation) === null) {
            return $this->notFound();
        }
        $manifest = $this->streaming->getSubtitleManifest(
            PublicId::fromString($jobPublicId),
            $language,
            $generation,
            time(),
            $request->query->getString('revision') ?: null,
            self::receiver($request->query->getString('token')),
        );

        return $this->manifestResponse($manifest);
    }

    #[OA\Operation\Get(
        path: '/api/receiver/transcode/{jobPublicId}/subtitles/{language}/full.vtt',
        summary: 'Get a granted receiver subtitle segment',
        responses: [new OA\Response(response: '200', description: 'WebVTT subtitle')],
    )]
    #[Route('/{jobPublicId}/subtitles/{language}/{segment}.vtt', name: 'subtitle_segment', requirements: ['segment' => 'full'], methods: ['GET'])]
    public function subtitleSegment(string $jobPublicId, string $language, string $segment, Request $request): Response
    {
        $generation = $request->query->getInt('generation');
        if ($this->jobGrant($request, $jobPublicId, $generation) === null) {
            return $this->notFound();
        }
        try {
            $path = $this->streaming->getSubtitleSegmentPath(
                PublicId::fromString($jobPublicId),
                $language,
                $segment,
                $generation,
                $request->query->getString('revision') ?: null,
            );
        } catch (SubtitleAssetPending) {
            return new Response('', Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '2']);
        }
        if ($path === null) {
            return $this->notFound();
        }

        return $this->streamFile($path, 'text/vtt');
    }

    /** @return array<string,mixed>|null */
    private function videoGrant(Request $request): ?array
    {
        $grant = $this->grants->resolve($request->query->getString('token'));

        return $grant !== null && ($grant['media_kind'] ?? null) === 'video' ? $grant : null;
    }

    /** @return array<string,mixed>|null */
    private function jobGrant(Request $request, string $jobPublicId, int $generation): ?array
    {
        if ($generation < 1) {
            return null;
        }
        $grant = $this->videoGrant($request);
        if ($grant === null || !$this->isHls($grant)) {
            return null;
        }
        $jobs = $grant['delivery']['jobs'] ?? [];
        if (!is_array($jobs)) {
            return null;
        }
        foreach ($jobs as $job) {
            if (is_array($job) && ($job['jobId'] ?? null) === $jobPublicId && ($job['generation'] ?? null) === $generation) {
                return $grant;
            }
        }

        return null;
    }

    /** @param array<string,mixed> $grant */
    private function isHls(array $grant): bool
    {
        return is_array($grant['delivery'] ?? null) && ($grant['delivery']['kind'] ?? null) === 'hls';
    }

    /** @return array{base:string,token:string} */
    private static function receiver(string $token): array
    {
        return ['base' => '/api/receiver', 'token' => $token];
    }

    private function manifestResponse(string $manifest): Response
    {
        $available = str_contains($manifest, '#EXTINF:') || str_contains($manifest, '#EXT-X-STREAM-INF:');
        $headers = [
            'Cache-Control' => 'no-store',
            'Content-Type' => 'application/vnd.apple.mpegurl',
        ];
        if (!$available) {
            $headers['Retry-After'] = '2';
        }

        return new StreamedResponse(static fn() => print $manifest, $available ? 200 : 503, $headers);
    }

    private function streamFile(string $path, string $contentType): Response
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return $this->notFound();
        }
        $size = filesize($path);
        if ($size === false || $size <= 0) {
            return new Response('', Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '2']);
        }

        return new StreamedResponse(
            static function () use ($path): void {
                $stream = @fopen($path, 'rb');
                if ($stream === false) {
                    return;
                }
                fpassthru($stream);
                fclose($stream);
            },
            200,
            [
                'Content-Type' => $contentType,
                'Content-Length' => (string) $size,
                'Cache-Control' => 'no-store',
            ],
        );
    }

    private function notFound(): Response
    {
        return new JsonResponse(['error' => 'Playback media is unavailable.'], Response::HTTP_NOT_FOUND, ['Cache-Control' => 'private, no-store']);
    }
}
