<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Transcode\Application\Port\AudioRenditionFormat;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class AudioRenditionInput
{
    /** The shape of key(); the media job script admits an audio job only under a key that matches it. */
    public const string KEY_PATTERN = '/\A[a-f0-9]{32}\z/D';

    /** Songs are shorter, and a conversion of more holds its slot for minutes. */
    private const int LONG_MS = 600_000;

    public function __construct(
        public string $trackKey,
        public string $sourceSignature,
        public string $sourcePath,
        public AudioRenditionFormat $format,
        public ?int $bitrate,
        public string $outputDirectory,
        public string $mode = 'encode',
        public ?int $streamIndex = null,
        public ?string $outputContainer = null,
        public ?string $sourceHash = null,
        /** The length of the audio, when it is known; it is no part of the identity. */
        public ?int $lengthMs = null,
    ) {
        if ($trackKey === '' || $sourceSignature === '' || basename($sourceSignature) !== $sourceSignature
            || !str_starts_with($sourcePath, '/') || !str_starts_with($outputDirectory, '/')
            || !in_array($mode, ['encode', 'copy'], true)
            || ($mode === 'encode' && ($bitrate === null || $bitrate < 1 || $streamIndex !== null || $outputContainer !== null || $sourceHash !== null))
            || ($mode === 'copy' && ($bitrate !== null || !$format->isCopied() || $streamIndex === null || $streamIndex < 0 || $outputContainer !== 'mp4'
                || $sourceHash === null || preg_match('/^[a-f0-9]{16}$/D', $sourceHash) !== 1))
        ) {
            throw new \InvalidArgumentException('Audio rendition requires a canonical source and absolute paths.');
        }
    }

    public static function copySourceSignature(
        string $sourcePath,
        string $sourceHash,
        int $streamIndex,
        int $modified,
        int $size,
        AudioRenditionFormat $codec = AudioRenditionFormat::Aac,
    ): string {
        return 'copy-' . $codec->value . '-mp4-' . $streamIndex . '-' . hash('xxh128', json_encode([$sourcePath, $sourceHash, $streamIndex, $modified, $size], JSON_THROW_ON_ERROR)) . '.m4a';
    }

    public function isLongConversion(): bool
    {
        return $this->mode === 'encode' && $this->lengthMs > self::LONG_MS;
    }

    public function key(): string
    {
        return hash('xxh128', json_encode([$this->trackKey, $this->sourceSignature, $this->mode, $this->format->value, $this->bitrate, $this->streamIndex, $this->outputContainer, $this->sourceHash], JSON_THROW_ON_ERROR));
    }
}
