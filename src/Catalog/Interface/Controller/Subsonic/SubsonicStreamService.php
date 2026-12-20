<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller\Subsonic;

use App\Media\Application\Port\StreamPortInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Exception\AudioRenditionFailedException;
use App\Transcode\Application\Exception\MediaEncodingProhibitedException;
use App\Transcode\Application\Port\AudioRendition;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\SwooleBinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serves authorized track bytes for the Subsonic stream and download endpoints. */
final readonly class SubsonicStreamService
{
    public function __construct(
        private StreamPortInterface $streams,
        private AudioRenditionPortInterface $renditions,
        private MediaExecutionPolicyInterface $executionPolicy,
        private SystemSettingsPortInterface $settings,
    ) {
    }

    public function deliver(
        PublicId $trackId,
        string $protocolFormat,
        ?string $requestedFormat,
        ?int $maxBitRateKbps,
        bool $download = false,
    ): Response {
        try {
            $path = $this->streams->resolveTrackPath($trackId);
            $metadata = $this->streams->getTrackMetadata($trackId);
        } catch (\InvalidArgumentException|ConflictException) {
            return SubsonicResponse::error(70, 'Requested data was not found.', $protocolFormat);
        }
        if (!is_file($path) || !is_readable($path)) {
            return SubsonicResponse::error(70, 'Requested data was not found.', $protocolFormat);
        }

        if ($download) {
            return $this->fileResponse($path, $metadata->mimeType);
        }

        $format = $requestedFormat === null || $requestedFormat === '' ? null : strtolower($requestedFormat);
        $maxBitRateKbps = $maxBitRateKbps !== null && $maxBitRateKbps > 0 ? $maxBitRateKbps : null;
        if ($format === 'raw' || ($format === null && $maxBitRateKbps === null)) {
            return $this->fileResponse($path, $metadata->mimeType);
        }
        if ($format === null) {
            $format = 'mp3';
        }
        $renditionFormat = AudioRenditionFormat::tryFrom($format);
        if ($renditionFormat === null) {
            return SubsonicResponse::error(0, 'Unsupported stream format.', $protocolFormat);
        }

        $maxBitrate = max(1, (int) $this->settings->get(TranscodeSettingDefinitions::MAX_BITRATE)) * 1000;
        $targetBitrate = min($maxBitRateKbps === null ? $maxBitrate : $maxBitRateKbps * 1000, $maxBitrate);
        if ($this->executionPolicy->permits(MediaOperation::AudioEncode)
            && $this->settings->get(TranscodeSettingDefinitions::ENABLED) !== true) {
            return SubsonicResponse::error(0, 'Audio transcoding is turned off on this server.', $protocolFormat);
        }

        try {
            $rendition = $this->renditions->open($trackId->toString(), $path, $renditionFormat, $targetBitrate);
        } catch (MediaEncodingProhibitedException $error) {
            return SubsonicResponse::error(0, $error->getMessage(), $protocolFormat);
        } catch (AudioRenditionBusyException) {
            return SubsonicResponse::error(0, 'Every audio slot is busy; try again shortly.', $protocolFormat);
        } catch (AudioRenditionFailedException) {
            return SubsonicResponse::error(0, 'Audio transcoding failed.', $protocolFormat);
        }

        return $rendition->isComplete()
            ? $this->fileResponse((string) $rendition->path, $rendition->mimeType())
            : $this->progressiveResponse($rendition);
    }

    private function fileResponse(string $path, string $mimeType): Response
    {
        $response = new SwooleBinaryFileResponse($path);
        $response->headers->set('Content-Type', $mimeType);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Content-Disposition', ResponseHeaderBag::DISPOSITION_ATTACHMENT);
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $response;
    }

    private function progressiveResponse(AudioRendition $rendition): Response
    {
        return new StreamedResponse(
            static function () use ($rendition): void {
                foreach ($rendition->chunks() as $chunk) {
                    echo $chunk;
                    flush();
                }
            },
            Response::HTTP_OK,
            [
                'Content-Type' => $rendition->mimeType(),
                'Accept-Ranges' => 'none',
                'Cache-Control' => 'private, no-store',
            ],
        );
    }
}
