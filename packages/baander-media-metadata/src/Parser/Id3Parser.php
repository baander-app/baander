<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Parser;

use Baander\MediaMetadata\Model\Chapter;
use Baander\MediaMetadata\Model\ChapterList;
use Psr\Log\LoggerInterface;

/**
 * Low-level ID3v2/v1 tag parser.
 *
 * Reads ID3 metadata directly from the binary file:
 * - ID3v2: frame-based structure with text frames (T*), the individual
 *   artists, MusicBrainz artist ID and audiobook user text frames (TXXX),
 *   comments, CHAP chapters and APIC picture frames
 * - ID3v1: fixed-width 128-byte footer with basic fields
 *
 * Tag values come back as UTF-8 without terminators, byte-order marks or
 * surrounding whitespace, one entry per value; empty values are dropped.
 */
final class Id3Parser
{
    private const string ID3V2_SIGNATURE = 'ID3';
    private const string ID3V1_SIGNATURE = 'TAG';

    /** Each zero in a text ends a value, so a frame of zeros alone could hold millions of them. */
    private const int MAX_TEXT_BYTES = 1048576;
    private const int MAX_VALUES = 1000;

    private const int ENCODING_ISO_8859_1 = 0;
    private const int ENCODING_UTF_16 = 1;
    private const int ENCODING_UTF_16BE = 2;

    private const array TEXT_FRAMES = [
        'TIT2' => 'TITLE',
        'TPE1' => 'ARTIST',
        'TALB' => 'ALBUM',
        'TPE2' => 'ALBUMARTIST',
        'TCON' => 'GENRE',
        'TYER' => 'YEAR',
        'TDRC' => 'YEAR',
        'TRCK' => 'TRACKNUMBER',
        'TPOS' => 'DISCNUMBER',
        'TBPM' => 'BPM',
        'TCOM' => 'COMPOSER',
        'TLEN' => 'LENGTH',
    ];

    /** User text frames kept, by lowercase description, as Picard names them. */
    private const array USER_TEXT_FRAMES = [
        'artists' => 'ARTISTS',
        'musicbrainz artist id' => 'MUSICBRAINZ_ARTISTID',
        'musicbrainz album artist id' => 'MUSICBRAINZ_ALBUMARTISTID',
        'musicbrainz album id' => 'MUSICBRAINZ_ALBUMID',
        'barcode' => 'BARCODE',
        'catalognumber' => 'CATALOGNUMBER',
    ];

    /** User text frames of audiobook and podcast tools, kept under their description in capitals. */
    private const array SPOKEN_USER_TEXT_FRAMES = ['NARRATOR', 'SERIES', 'SERIES-PART', 'SUBTITLE', 'RELEASEDATE', 'ASIN', 'AUDIBLE_ASIN', 'ISBN', 'SEASON', 'EPISODE'];

    /** Text frames that iTunes named without the letter T: the name and the number of a movement. */
    private const array MOVEMENT_FRAMES = ['MVNM', 'MVIN'];

    private bool $isValid = false;
    private ?string $version = null;
    /** @var array<string, list<string>> */
    private array $tags = [];
    /** @var list<string> */
    private array $namedComments = [];
    /** @var list<array{type: int, mimeType: string, description: string, imageData: string, imageSize: int}> */
    private array $pictures = [];
    private ChapterList $chapters;

    public function __construct(
        private readonly string $filePath,
        private readonly LoggerInterface $logger,
    ) {
        $this->chapters = new ChapterList();
    }

    public function parse(): void
    {
        $handle = @fopen($this->filePath, 'rb');

        if ($handle === false) {
            throw new \RuntimeException("Cannot open ID3 file: {$this->filePath}");
        }

        try {
            $this->parseId3v2($handle);

            if (!$this->isValid) {
                $this->parseId3v1($handle);
            }

            if (!$this->isValid) {
                throw new \RuntimeException("No ID3 tags found in: {$this->filePath}");
            }

            $this->logger->debug('Id3Parser: parsed ID3 file', [
                'path' => $this->filePath,
                'version' => $this->version,
                'tags' => count($this->tags),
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

    public function getVersion(): ?string
    {
        return $this->version;
    }

    /** @return array<string, list<string>> */
    public function getTags(): array
    {
        return $this->tags;
    }

    /** @return list<array{type: int, mimeType: string, description: string, imageData: string, imageSize: int}> */
    public function getPictures(): array
    {
        return $this->pictures;
    }

    /** @return list<Chapter> */
    public function getChapters(): array
    {
        return $this->chapters->chapters();
    }

    // ---- Private methods ----

    /**
     * @param resource $handle
     */
    private function parseId3v2($handle): void
    {
        $header = fread($handle, 10);
        if (strlen($header) !== 10 || substr($header, 0, 3) !== self::ID3V2_SIGNATURE) {
            return;
        }
        $size = $this->syncSafeToInt(substr($header, 6, 4));
        if ($size > 16 * 1024 * 1024) {
            return;
        }
        $this->parseBytes($header . ($size > 0 ? stream_get_contents($handle, $size) : ''));
    }

    /** Parse a bounded ID3v2 tag already extracted from an audio container. */
    public function parseBytes(string $bytes): void
    {
        $this->tags = [];
        $this->pictures = [];
        $this->chapters = new ChapterList();
        $this->namedComments = [];
        $this->isValid = false;
        $this->version = null;
        if (strlen($bytes) < 10 || substr($bytes, 0, 3) !== self::ID3V2_SIGNATURE) {
            return;
        }
        $major = ord($bytes[3]);
        $flags = ord($bytes[5]);
        $sizeBytes = substr($bytes, 6, 4);
        if (!in_array($major, [3, 4], true) || preg_match('/[\x80-\xff]/', $sizeBytes) === 1) {
            return;
        }
        $size = $this->syncSafeToInt($sizeBytes);
        if ($size > 16 * 1024 * 1024 || $size > strlen($bytes) - 10) {
            return;
        }
        $data = substr($bytes, 10, $size);
        if (($flags & 0x80) !== 0 && $major === 3) {
            $data = str_replace("\xff\0", "\xff", $data);
        }
        if (($flags & 0x40) !== 0) {
            if (strlen($data) < 4) {
                return;
            }
            $extendedSize = $major === 4 ? $this->syncSafeToInt(substr($data, 0, 4)) : unpack('N', substr($data, 0, 4))[1] + 4;
            if ($extendedSize < 4 || $extendedSize > strlen($data)) {
                return;
            }
            $data = substr($data, $extendedSize);
        }
        $this->version = "ID3v2.{$major}." . ord($bytes[4]);
        $this->parseFrames($data, $major, ($flags & 0x80) !== 0);
        $this->addTag('COMMENT', $this->namedComments);
        $this->isValid = true;
    }

    private function parseFrames(string $tagData, int $majorVersion, bool $unsynchronised = false): void
    {
        foreach ($this->frames($tagData, $majorVersion, $unsynchronised) as [$frameId, $frameData]) {
            if ($frameId === 'APIC') {
                $this->parsePictureFrame($frameData);
            } elseif ($frameId === 'COMM') {
                $this->parseCommentFrame($frameData, $majorVersion);
            } elseif ($frameId === 'TXXX') {
                $this->parseUserTextFrame($frameData, $majorVersion);
            } elseif ($frameId === 'UFID') {
                $this->parseUniqueIdentifierFrame($frameData);
            } elseif ($frameId === 'CHAP') {
                $this->parseChapterFrame($frameData, $majorVersion);
            } elseif ($frameId === 'WFED') {
                // iTunes writes the feed's address as text, with its encoding in front.
                $this->addTag('WFED', [trim($frameData, "\0..\x20")] |> self::nonEmpty(...));
            } elseif (str_starts_with($frameId, 'T') || in_array($frameId, self::MOVEMENT_FRAMES, true)) {
                $this->parseTextFrame($frameId, $frameData, $majorVersion);
            }
        }
    }

    /** @return \Generator<int, array{string, string}> the ID and the data of each frame that is neither compressed nor encrypted */
    private function frames(string $tagData, int $majorVersion, bool $unsynchronised): \Generator
    {
        $offset = 0;
        $tagSize = strlen($tagData);

        // A frame header is 10 bytes (4 id + 4 size + 2 flags). Stop once fewer
        // than 10 bytes remain rather than reading past the buffer.
        while ($offset + 10 <= $tagSize) {
            if (ord($tagData[$offset]) === 0) {
                break; // Padding
            }

            $frameId = substr($tagData, $offset, 4);
            $offset += 4;

            // Frame size: ID3v2.4 encodes it syncsafe (7 bits/byte); ID3v2.3 uses
            // plain 32-bit big-endian. Decoding v2.4 as big-endian inflates the
            // size ~16x, overshoots the offset, and drops every frame after the
            // first — so most v2.4 tags came back with only one frame parsed.
            $sizeBytes = substr($tagData, $offset, 4);
            $offset += 4;
            $frameSize = $majorVersion >= 4
                ? $this->syncSafeToInt($sizeBytes)
                : ord($sizeBytes[0]) << 24
                    | ord($sizeBytes[1]) << 16
                    | ord($sizeBytes[2]) << 8
                    | ord($sizeBytes[3]);

            $frameFlags = ord($tagData[$offset + 1]);
            $offset += 2;

            if ($offset + $frameSize > $tagSize) {
                break; // Truncated/corrupt frame — stop instead of reading past the buffer
            }

            $frameData = substr($tagData, $offset, $frameSize);
            $offset += $frameSize;

            if ($frameSize === 0 || ($frameFlags & ($majorVersion === 4 ? 0x4d : 0xe0)) !== 0) {
                continue;
            }
            if ($majorVersion === 4 && ($unsynchronised || ($frameFlags & 0x02) !== 0)) {
                $frameData = str_replace("\xff\0", "\xff", $frameData);
            }
            yield [$frameId, $frameData];
        }
    }

    private function parseUniqueIdentifierFrame(string $data): void
    {
        $separator = strpos($data, "\0");
        if ($separator === false || substr($data, 0, $separator) !== 'http://musicbrainz.org') {
            return;
        }

        $identifier = trim(substr($data, $separator + 1), " \t\n\r\0\x0B");
        if ($identifier !== '') {
            $this->addTag('MUSICBRAINZ_TRACKID', [$identifier]);
        }
    }

    /** Structure: element ID (terminated), beginning and end in milliseconds, two byte offsets, then frames of its own. */
    private function parseChapterFrame(string $data, int $majorVersion): void
    {
        $times = (int) strpos($data, "\0") + 1;
        if (strlen($data) < $times + 16) {
            return;
        }
        [1 => $start, 2 => $end] = unpack('N2', $data, $times);
        $title = '';
        foreach ($this->frames(substr($data, $times + 16), $majorVersion, false) as [$frameId, $frameData]) {
            if ($frameId === 'TIT2') {
                $title = $this->decodeStrings(substr($frameData, 1), ord($frameData[0]))[0];
            }
        }
        $this->chapters->add($title, $start / 1000, $end / 1000);
    }

    private function parseTextFrame(string $frameId, string $data, int $majorVersion): void
    {
        $strings = $this->decodeStrings(substr($data, 1), ord($data[0]));

        $this->addTag(self::TEXT_FRAMES[$frameId] ?? $frameId, self::values($strings, $majorVersion));
    }

    /**
     * Parse a TXXX (user text) frame and keep it when its description is known.
     *
     * Structure: encoding (1) + description (terminated) + value(s).
     */
    private function parseUserTextFrame(string $data, int $majorVersion): void
    {
        $strings = $this->decodeStrings(substr($data, 1), ord($data[0]));
        $description = array_shift($strings);
        $tagName = self::USER_TEXT_FRAMES[strtolower($description)] ?? null;

        if ($tagName === null) {
            if (in_array(strtoupper($description), self::SPOKEN_USER_TEXT_FRAMES, true)) {
                $this->addTag(strtoupper($description), self::values($strings, $majorVersion));
            }

            return;
        }

        $values = self::values($strings, $majorVersion);
        // Picard joins several values with "/" in ID3v2.3. A MusicBrainz ID never contains one, so
        // IDs split in any version; other values split in ID3v2.3 only, where a name such as "AC/DC"
        // splits as well. A catalogue number such as "UICY-1234/5" is kept beside its parts.
        if ($majorVersion < 4 || str_starts_with($tagName, 'MUSICBRAINZ_')) {
            $whole = $tagName === 'CATALOGNUMBER' ? $values : [];
            $values = [...$whole, ...self::splitOnSlashes($values)] |> array_unique(...) |> array_values(...);
        }

        $this->addTag($tagName, array_map(trim(...), $values) |> self::nonEmpty(...));
    }

    /**
     * Parse a COMM (comment) frame. The comment without a name is that of the listener, and comes
     * before those that programs name.
     *
     * Structure: encoding (1) + language (3) + short description (terminated) + full text.
     */
    private function parseCommentFrame(string $data, int $majorVersion): void
    {
        if (strlen($data) < 5) {
            return;
        }

        $strings = $this->decodeStrings(substr($data, 4), ord($data[0]));
        $name = array_shift($strings);
        // iTunes keeps the volume and the gaps of the audio in such frames.
        if (str_starts_with($name, 'iTun')) {
            return;
        }
        $values = self::values($strings, $majorVersion);
        if ($name === '') {
            $this->addTag('COMMENT', $values);
        } else {
            array_push($this->namedComments, ...$values);
        }
    }

    private function parsePictureFrame(string $data): void
    {
        if (strlen($data) < 4) {
            return;
        }
        $offset = 0;
        $encoding = ord($data[$offset]);
        $offset += 1;

        // MIME type (null-terminated)
        $mimeEnd = strpos($data, "\0", $offset);
        if ($mimeEnd === false || $mimeEnd + 1 >= strlen($data)) {
            return;
        }

        $mimeType = substr($data, $offset, $mimeEnd - $offset);
        $offset = $mimeEnd + 1;

        // Picture type (1 byte)
        $pictureType = ord($data[$offset]);
        $offset += 1;

        // Description (terminated in its own encoding)
        $descEnd = $this->findTerminator($data, $encoding, $offset);
        if ($descEnd === null) {
            return;
        }

        $description = $this->decodeText(substr($data, $offset, $descEnd - $offset), $encoding);
        $offset = $descEnd + (self::isUtf16($encoding) ? 2 : 1);

        $imageData = substr($data, $offset);

        $this->pictures[] = [
            'type' => $pictureType,
            'mimeType' => $mimeType,
            'description' => $description,
            'imageData' => $imageData,
            'imageSize' => strlen($imageData),
        ];
    }

    /**
     * @param resource $handle
     */
    private function parseId3v1($handle): void
    {
        fseek($handle, -128, SEEK_END);
        $signature = fread($handle, 3);

        if ($signature !== self::ID3V1_SIGNATURE) {
            return;
        }

        $this->version = 'ID3v1';

        $tag = (string) fread($handle, 125);
        // A zero before the last two bytes makes the second last one a track number, as ID3v1.1 defines it.
        $hasTrack = substr($tag, 122, 1) === "\0" && substr($tag, 123, 1) !== "\0";
        $fields = [
            'TITLE' => [0, 30],
            'ARTIST' => [30, 30],
            'ALBUM' => [60, 30],
            'YEAR' => [90, 4],
            'COMMENT' => [94, $hasTrack ? 28 : 30],
        ];

        foreach ($fields as $name => [$offset, $length]) {
            $value = $this->decodeText(substr($tag, $offset, $length), self::ENCODING_ISO_8859_1) |> trim(...);
            if ($value !== '') {
                $this->tags[$name][] = $value;
            }
        }
        if ($hasTrack) {
            $this->tags['TRACKNUMBER'][] = (string) ord($tag[123]);
        }
        $this->isValid = true;
    }

    /** @param list<string> $values */
    private function addTag(string $name, array $values): void
    {
        foreach ($values as $value) {
            $this->tags[$name][] = $value;
        }
    }

    /**
     * Decode terminator-separated strings, keeping empty ones so a leading
     * description keeps its position.
     *
     * The whole body is decoded first, so a UTF-16 terminator is only ever
     * matched on a code-unit boundary.
     *
     * @return non-empty-list<string>
     */
    private function decodeStrings(string $data, int $encoding): array
    {
        $text = $this->decodeText(substr($data, 0, self::MAX_TEXT_BYTES), $encoding);
        $strings = explode("\0", $text, self::MAX_VALUES + 1);

        return array_map(self::cleanText(...), array_slice($strings, 0, self::MAX_VALUES));
    }

    private function decodeText(string $data, int $encoding): string
    {
        return match ($encoding) {
            self::ENCODING_ISO_8859_1 => mb_convert_encoding($data, 'UTF-8', 'ISO-8859-1'),
            // With a byte-order mark; mbstring reads big-endian when it is missing.
            self::ENCODING_UTF_16 => mb_convert_encoding($data, 'UTF-8', 'UTF-16'),
            self::ENCODING_UTF_16BE => mb_convert_encoding($data, 'UTF-8', 'UTF-16BE'),
            // UTF-8, with any invalid byte sequence replaced, as PostgreSQL refuses text that is not UTF-8.
            default => mb_scrub($data, 'UTF-8'),
        };
    }

    /**
     * Offset of the first terminator at or after $from: one NUL byte, or for
     * UTF-16 a NUL pair on a code-unit boundary.
     */
    private function findTerminator(string $data, int $encoding, int $from): ?int
    {
        if (!self::isUtf16($encoding)) {
            $position = strpos($data, "\0", $from);

            return $position === false ? null : $position;
        }

        for ($position = strpos($data, "\0\0", $from); $position !== false; $position = strpos($data, "\0\0", $position + 1)) {
            if (($position - $from) % 2 === 0) {
                return $position;
            }
        }

        return null;
    }

    private static function isUtf16(int $encoding): bool
    {
        return $encoding === self::ENCODING_UTF_16 || $encoding === self::ENCODING_UTF_16BE;
    }

    /** Drop byte-order marks (a later UTF-16 value carries its own) and surrounding whitespace. */
    private static function cleanText(string $text): string
    {
        return str_replace("\u{FEFF}", '', $text) |> trim(...);
    }

    /**
     * The non-empty values among a frame's strings. ID3v2.4 separates several
     * values with a terminator; earlier versions ignore what follows the first.
     *
     * @param list<string> $strings
     *
     * @return list<string>
     */
    private static function values(array $strings, int $majorVersion): array
    {
        return ($majorVersion >= 4 ? $strings : array_slice($strings, 0, 1)) |> self::nonEmpty(...);
    }

    /**
     * @param list<string> $strings
     *
     * @return list<string>
     */
    private static function nonEmpty(array $strings): array
    {
        return array_values(array_filter($strings, static fn (string $value): bool => $value !== ''));
    }

    /**
     * @param list<string> $values
     *
     * @return non-empty-list<string> the parts of the values between slashes, in order
     */
    private static function splitOnSlashes(array $values): array
    {
        return explode('/', implode('/', $values));
    }

    private function syncSafeToInt(string $bytes): int
    {
        $result = 0;

        foreach (str_split($bytes) as $i => $byte) {
            $result |= ord($byte) << (7 * (3 - $i));
        }

        return $result;
    }
}
