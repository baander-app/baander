<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Parser;

use Psr\Log\LoggerInterface;

/**
 * Low-level OGG Vorbis parser.
 *
 * Extracts Vorbis comments from the OGG container by parsing
 * OGG pages and locating the comment header packet.
 */
final class OggParser
{
    private const string OGG_SIGNATURE = 'OggS';
    private const string VORBIS_COMMENT_SIGNATURE = "\x03vorbis";
    private const string OPUS_TAGS_SIGNATURE = 'OpusTags';

    /**
     * The comment header is the second packet of its stream, so a file without one is not read to its end. The limit is
     * that of an ID3 tag, and every comment is copied a few times on the way.
     */
    private const int MAX_BYTES = 16777216;
    private const int MAX_COMMENTS = 65536;

    private bool $isValid = false;
    /** @var array{vendor: string, comments: array<string, list<string>>}|null */
    private ?array $vorbisCommentBlock = null;
    /** @var list<array{type: int, mimeType: string, description: string, width: int, height: int, colorDepth: int, colorCount: int, imageData: string, imageSize: int}|array{}> */
    private array $pictures = [];

    public function __construct(
        private readonly string $filePath,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function parse(): void
    {
        $handle = @fopen($this->filePath, 'rb');

        if ($handle === false) {
            throw new \RuntimeException("Cannot open OGG file: {$this->filePath}");
        }

        try {
            $signature = fread($handle, 4);

            if ($signature !== self::OGG_SIGNATURE) {
                throw new \RuntimeException("Not an OGG file: {$this->filePath}");
            }

            // Rewind so parseOggPages reads the full page header from byte 0
            fseek($handle, 0);

            $this->parseOggPages($handle);

            if (!$this->isValid) {
                throw new \RuntimeException("No Vorbis comments found in: {$this->filePath}");
            }

            $this->logger->debug('OggParser: parsed OGG file', [
                'path' => $this->filePath,
                'has_comments' => $this->vorbisCommentBlock !== null,
                'pictures' => count($this->pictures),
            ]);
        } finally {
            fclose($handle);
        }
    }

    public function isValid(): bool
    {
        return $this->isValid;
    }

    /** @return array{vendor: string, comments: array<string, list<string>>}|null */
    public function getVorbisCommentBlock(): ?array
    {
        return $this->vorbisCommentBlock;
    }

    /** @return list<array{type: int, mimeType: string, description: string, width: int, height: int, colorDepth: int, colorCount: int, imageData: string, imageSize: int}|array{}> */
    public function getPictures(): array
    {
        return $this->pictures;
    }

    public function hasVorbisComments(): bool
    {
        return $this->vorbisCommentBlock !== null;
    }

    // ---- Private methods ----

    /**
     * Reads the packets of the file up to the comment header. A packet consists of segments of 255 bytes and ends with
     * a shorter one, on the same page or on a later page of its stream.
     *
     * @param resource $handle
     */
    private function parseOggPages($handle): void
    {
        /** @var array<string, string> $packets the unfinished packet of each stream, by the stream's serial number */
        $packets = [];
        $read = 0;
        while (true) {
            $pageHeader = (string) fread($handle, 27);
            if (strlen($pageHeader) < 27 || substr($pageHeader, 0, 4) !== self::OGG_SIGNATURE) {
                return;
            }
            $count = ord($pageHeader[26]);
            $table = $count === 0 ? '' : (string) fread($handle, $count);
            $segments = unpack('C*', $table) ?: [];
            $size = array_sum($segments);
            $page = $size === 0 ? '' : (string) stream_get_contents($handle, $size);
            $read += strlen($pageHeader) + $count + $size;
            if (strlen($page) < $size || $read > self::MAX_BYTES) {
                return;
            }

            $serial = substr($pageHeader, 14, 4);
            $packets[$serial] ??= '';
            $offset = 0;
            foreach ($segments as $length) {
                $packets[$serial] .= substr($page, $offset, $length);
                $offset += $length;
                if ($length < 255) {
                    if ($this->parseCommentHeader($packets[$serial])) {
                        return;
                    }
                    $packets[$serial] = '';
                }
            }
        }
    }

    private function parseCommentHeader(string $packet): bool
    {
        foreach ([self::VORBIS_COMMENT_SIGNATURE, self::OPUS_TAGS_SIGNATURE] as $signature) {
            if (str_starts_with($packet, $signature)) {
                $comments = substr($packet, strlen($signature));
                $this->parseVorbisCommentData($comments);

                return $this->isValid = true;
            }
        }

        return false;
    }
    private function parseVorbisCommentData(string $data): void
    {
        $offset = 0;

        if (strlen($data) < $offset + 4) {
            return;
        }

        $vendorLength = unpack('V', substr($data, $offset, 4))[1];
        $offset += 4;

        if (strlen($data) < $offset + $vendorLength) {
            return;
        }

        $vendor = substr($data, $offset, $vendorLength);
        $offset += $vendorLength;

        if (strlen($data) < $offset + 4) {
            return;
        }

        $commentCount = unpack('V', substr($data, $offset, 4))[1];
        $offset += 4;

        $this->logger->debug('OggParser: parsing Vorbis comments', [
            'vendor' => $vendor,
            'comment_count' => $commentCount,
        ]);

        $comments = [];

        for ($i = 0; $i < min($commentCount, self::MAX_COMMENTS); $i++) {
            if (strlen($data) < $offset + 4) {
                break;
            }

            $commentLength = unpack('V', substr($data, $offset, 4))[1];
            $offset += 4;

            if (strlen($data) < $offset + $commentLength) {
                break;
            }

            $commentString = substr($data, $offset, $commentLength);
            $offset += $commentLength;

            $parts = explode('=', $commentString, 2);

            if (count($parts) === 2) {
                $field = strtoupper($parts[0]);
                $comments[$field][] = $parts[1];

                if ($field === 'COVERART' || $field === 'METADATA_BLOCK_PICTURE') {
                    $this->parseCoverArt($field, $parts[1]);
                }
            }
        }

        $this->vorbisCommentBlock = [
            'vendor' => $vendor,
            'comments' => $comments,
        ];

        $this->logger->debug('OggParser: parsed Vorbis comments', [
            'fields' => array_keys($comments),
        ]);
    }

    private function parseCoverArt(string $field, string $value): void
    {
        try {
            if ($field === 'METADATA_BLOCK_PICTURE') {
                $pictureData = base64_decode($value, true);

                if ($pictureData !== false) {
                    $picture = FlacParser::parsePictureBlock($pictureData);

                    if ($picture !== []) {
                        $this->pictures[] = $picture;
                    }
                }
            } elseif ($field === 'COVERART') {
                $imageData = base64_decode($value, true);

                if ($imageData !== false) {
                    $this->pictures[] = [
                        'type' => 3, // Cover front
                        'mimeType' => $this->detectMimeType($imageData),
                        'description' => '',
                        'width' => 0,
                        'height' => 0,
                        'colorDepth' => 0,
                        'colorCount' => 0,
                        'imageData' => $imageData,
                        'imageSize' => strlen($imageData),
                    ];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('OggParser: failed to parse cover art', [
                'field' => $field,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function detectMimeType(string $imageData): string
    {
        $bytes = substr($imageData, 0, 4);

        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }

        if (str_starts_with($bytes, "\x89\x50\x4E\x47")) {
            return 'image/png';
        }

        if (str_starts_with($bytes, 'GIF')) {
            return 'image/gif';
        }

        return 'image/unknown';
    }
}
