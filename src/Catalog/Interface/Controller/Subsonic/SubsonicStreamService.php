<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller\Subsonic;

use App\Media\Application\Port\StreamPortInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Http\LibraryFileResponse;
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

    /** @throws SubsonicError when the file cannot be served */
    public function deliver(
        PublicId $trackId,
        ?string $requestedFormat,
        ?int $maxBitRateKbps,
        bool $download = false,
    ): Response {
        try {
            $path = $this->streams->resolveTrackPath($trackId);
            $metadata = $this->streams->getTrackMetadata($trackId);
        } catch (\InvalidArgumentException|ConflictException) {
            throw SubsonicError::notFound();
        }
        if (!is_file($path) || !is_readable($path)) {
            throw SubsonicError::notFound();
        }

        if ($download) {
            return self::original($path, $metadata->mimeType);
        }

        $format = strtolower($requestedFormat ?? '');
        if ($format === 'raw' || self::satisfies($metadata->mimeType, $metadata->codec, $metadata->bitrate, $format, $maxBitRateKbps)) {
            return self::original($path, $metadata->mimeType);
        }
        $renditionFormat = AudioRenditionFormat::tryFrom($format) ?? AudioRenditionFormat::Mp3;

        $maxBitrate = max(1, (int) $this->settings->get(TranscodeSettingDefinitions::MAX_BITRATE)) * 1000;
        $targetBitrate = min($maxBitRateKbps === null ? $maxBitrate : $maxBitRateKbps * 1000, $maxBitrate);
        if ($this->executionPolicy->permits(MediaOperation::AudioEncode)
            && $this->settings->get(TranscodeSettingDefinitions::ENABLED) !== true) {
            throw new SubsonicError('Audio transcoding is turned off on this server.', SubsonicError::GENERIC);
        }

        try {
            $rendition = $this->renditions->open($trackId->toString(), $path, $renditionFormat, $targetBitrate);
        } catch (MediaEncodingProhibitedException $error) {
            throw new SubsonicError($error->getMessage(), SubsonicError::GENERIC);
        } catch (AudioRenditionBusyException) {
            throw new SubsonicError('Every audio slot is busy; try again shortly.', SubsonicError::GENERIC);
        } catch (AudioRenditionFailedException) {
            throw new SubsonicError('Audio transcoding failed.', SubsonicError::GENERIC);
        }

        return $rendition->isComplete()
            ? self::attachment(new SwooleBinaryFileResponse((string) $rendition->path), $rendition->mimeType())
            : $this->progressiveResponse($rendition);
    }

    /**
     * Whether the file itself is what the client asked for: in the format it named, if it named one
     * that files are encoded to, and within the bitrate it set, if it set one. Encoding such a file
     * again would only lose quality.
     */
    private static function satisfies(string $mimeType, ?string $codec, ?int $bitrate, string $format, ?int $maxBitRateKbps): bool
    {
        $target = AudioRenditionFormat::tryFrom($format);
        $isFormat = $target === null || $target->mimeType() === $mimeType && $format === strtolower($codec ?? '');

        return $isFormat && ($maxBitRateKbps === null || $bitrate !== null && $bitrate <= $maxBitRateKbps * 1000);
    }

    /** @throws SubsonicError when the file is gone */
    private static function original(string $path, string $mimeType): Response
    {
        return self::attachment(LibraryFileResponse::open($path) ?? throw SubsonicError::notFound(), $mimeType);
    }

    private static function attachment(SwooleBinaryFileResponse $response, string $mimeType): Response
    {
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
