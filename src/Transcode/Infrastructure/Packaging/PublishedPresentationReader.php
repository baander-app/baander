<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Packaging;

use App\Transcode\Application\DTO\MediaTrack;
use DOMElement;
use DOMXPath;
use UnexpectedValueException;

/** Reads one atomic native index; only closed generation-local files are published. */
final class PublishedPresentationReader
{
    private const string NS = 'urn:mpeg:dash:schema:mpd:2011';
    private const int MAX_BYTES = 4_194_304;
    private const int MAX_SEGMENTS = 10_000;
    private const int MAX_INITIALIZATION_BYTES = 1_048_576;

    public function read(string $directory): ?PublishedPresentation
    {
        return $this->readPresentation($directory, true);
    }

    /** Reads the bounded timeline only; callers must validate each file they serve. */
    public function readIndex(string $directory): ?PublishedPresentation
    {
        return $this->readPresentation($directory, false);
    }

    public function isCompleteInitialization(string $path): bool
    {
        return $this->completeFile($path, ['ftyp', 'moov']);
    }

    public function isCompleteSegment(string $path): bool
    {
        return $this->completeFile($path, ['moof', 'mdat']);
    }

    private function readPresentation(string $directory, bool $validateFiles): ?PublishedPresentation
    {
        $path = rtrim($directory, '/') . '/manifest.mpd';
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            return null;
        }
        try {
            $source = stream_get_contents($stream, self::MAX_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if ($source === false || strlen($source) > self::MAX_BYTES || stripos($source, '<!DOCTYPE') !== false) {
            return null;
        }
        $xml = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$xml->loadXML($source, LIBXML_NONET) || $xml->doctype !== null) {
                return null;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root = $xml->documentElement;
        if ($root === null || $root->localName !== 'MPD' || $root->namespaceURI !== self::NS
            || !in_array($root->getAttribute('type'), ['dynamic', 'static'], true)) {
            return null;
        }
        $xpath = new DOMXPath($xml);
        $xpath->registerNamespace('m', self::NS);
        $periods = $xpath->query('/m:MPD/m:Period');
        if ($periods === false || $periods->length !== 1 || !($periods->item(0) instanceof DOMElement)) {
            return null;
        }
        $period = $periods->item(0);
        $representations = $xpath->query('m:AdaptationSet/m:Representation', $period);
        if ($representations === false || $representations->length < 1 || $representations->length > 2) {
            return null;
        }
        try {
            $tracks = [];
            foreach ($representations as $representation) {
                if (!$representation instanceof DOMElement || !$representation->parentNode instanceof DOMElement) {
                    return null;
                }
                $adaptation = $representation->parentNode;
                $kind = MediaTrack::tryFrom($adaptation->getAttribute('contentType'));
                if ($kind === null || isset($tracks[$kind->value])) {
                    return null;
                }
                $id = $kind === MediaTrack::Video ? '0' : '1';
                if ($representation->getAttribute('id') !== $id
                    || $representation->getAttribute('mimeType') !== $kind->value . '/mp4') {
                    return null;
                }
                $templates = $xpath->query('m:SegmentTemplate', $representation);
                if ($templates === false || $templates->length !== 1 || !$templates->item(0) instanceof DOMElement) {
                    return null;
                }
                $template = $templates->item(0);
                if ($template->getAttribute('initialization') !== 'init-$RepresentationID$.mp4'
                    || $template->getAttribute('media') !== 'track-$RepresentationID$-seg-$Number%05d$.m4s') {
                    return null;
                }
                $timescale = $this->integer($template->getAttribute('timescale'), 1);
                $offset = $this->integer($template->getAttribute('presentationTimeOffset') ?: '0');
                $number = $this->integer($template->getAttribute('startNumber') ?: '1', 1);
                $points = $xpath->query('m:SegmentTimeline/m:S', $template);
                if ($points === false || $points->length === 0) {
                    return null;
                }
                $segments = [];
                $end = 0;
                foreach ($points as $point) {
                    if (!$point instanceof DOMElement) {
                        return null;
                    }
                    $start = $point->hasAttribute('t') ? $this->integer($point->getAttribute('t')) : $end;
                    $duration = $this->integer($point->getAttribute('d'), 1);
                    $repeat = $this->integer($point->getAttribute('r') ?: '0');
                    if ($start < $end || $repeat >= self::MAX_SEGMENTS || count($segments) + $repeat + 1 > self::MAX_SEGMENTS
                        || $duration > intdiv(PHP_INT_MAX - $start, $repeat + 1) || $number > PHP_INT_MAX - $repeat - 1) {
                        return null;
                    }
                    for ($index = 0; $index <= $repeat; ++$index) {
                        $file = sprintf('track-%s-seg-%05d.m4s', $id, $number);
                        if ($validateFiles && !$this->isCompleteSegment($directory . '/' . $file)) {
                            return null;
                        }
                        $segments[] = new PublishedSegment(count($segments), $number++, $start, $duration, $file);
                        $start += $duration;
                    }
                    $end = $start;
                }
                $init = 'init-' . $id . '.mp4';
                if ($validateFiles && !$this->isCompleteInitialization($directory . '/' . $init)) {
                    return null;
                }
                $codec = $representation->getAttribute('codecs');
                // FFmpeg's DASH muxer names no codec for copied TrueHD or DTS, nor for VVC, whose
                // codec string it cannot build; the track's sample entry carries both.
                if ($codec === '' && $kind === MediaTrack::Audio) {
                    $codec = $this->audioSampleEntryCodec($directory . '/' . $init) ?? '';
                } elseif ($codec === '') {
                    $codec = $this->videoSampleEntryCodec($directory . '/' . $init) ?? '';
                }
                if ($codec === '' || strlen($codec) > 128 || str_contains($codec, ',')) {
                    return null;
                }
                $tracks[$kind->value] = new PublishedTrack($kind, $id, $codec, $timescale, $offset, $init, $segments,
                    $this->attributes($representation, ['id', 'mimeType', 'codecs', 'bandwidth', 'width', 'height', 'sar', 'frameRate', 'audioSamplingRate']),
                    $this->attributes($adaptation, ['id', 'contentType', 'startWithSAP', 'segmentAlignment', 'bitstreamSwitching', 'frameRate', 'maxWidth', 'maxHeight', 'par', 'lang']));
            }
            if (!isset($tracks[MediaTrack::Video->value])) {
                return null;
            }
            return new PublishedPresentation($root->getAttribute('type') === 'static',
                $this->attributes($root, ['type', 'profiles', 'mediaPresentationDuration', 'minimumUpdatePeriod', 'suggestedPresentationDelay', 'availabilityStartTime', 'publishTime', 'maxSegmentDuration', 'minBufferTime', 'timeShiftBufferDepth']),
                $this->attributes($period, ['id', 'start', 'duration']), $tracks);
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    private function integer(string $value, int $minimum = 0): int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed < $minimum) {
            throw new UnexpectedValueException('Invalid native media timeline integer.');
        }
        return $parsed;
    }

    /**
     * @param list<string> $names
     * @return array<string,string>
     */
    private function attributes(DOMElement $element, array $names): array
    {
        $attributes = [];
        foreach ($names as $name) {
            if ($element->hasAttribute($name)) {
                $value = $element->getAttribute($name);
                if (strlen($value) > 256) {
                    throw new UnexpectedValueException('Native media attribute exceeds its limit.');
                }
                $attributes[$name] = $value;
            }
        }
        return $attributes;
    }

    /**
     * The RFC 6381 name of an initialization segment's first audio sample entry: its four-character
     * type, such as `mlpa` for TrueHD, and for an MPEG-4 audio entry `mp4a` with the object type its
     * decoder configuration descriptor gives, such as `mp4a.a9` for DTS.
     */
    private function audioSampleEntryCodec(string $path): ?string
    {
        if (!$this->nonemptyFile($path) || filesize($path) > self::MAX_INITIALIZATION_BYTES) {
            return null;
        }
        $bytes = (string) @file_get_contents($path);
        $box = [0, strlen($bytes)];
        foreach (['moov', 'trak', 'mdia', 'minf', 'stbl', 'stsd'] as $type) {
            $box = $this->childBox($bytes, $type, $box[0], $box[1]);
            if ($box === null) {
                return null;
            }
        }
        // The full box header and entry count precede the first entry.
        $entry = $box[0] + 8;
        if ($entry + 8 > $box[1]) {
            return null;
        }
        $type = substr($bytes, $entry + 4, 4);
        if ($type !== 'mp4a') {
            return preg_match('/^[a-z0-9][a-z0-9.-]{3}$/D', $type) === 1 ? $type : null;
        }
        $end = $entry + self::number($bytes, $entry, 4);
        // A version 0 audio sample entry's fields end 36 bytes in, where its child boxes start.
        if ($end > $box[1] || $end < $entry + 36 || self::number($bytes, $entry + 16, 2) !== 0) {
            return null;
        }
        $esds = $this->childBox($bytes, 'esds', $entry + 36, $end);
        $objectType = $esds === null ? null : $this->decoderObjectType(substr($bytes, $esds[0] + 4, $esds[1] - $esds[0] - 4));

        return $objectType === null ? null : sprintf('mp4a.%02x', $objectType);
    }

    /**
     * The RFC 6381 name of an initialization segment's first video sample entry when it is VVC:
     * `vvc1.<profile_idc>.<tier><level_idc>.C<base32 constraints>` from its `vvcC` record, the
     * form ISO/IEC 14496-15 registers and GPAC emits.
     */
    private function videoSampleEntryCodec(string $path): ?string
    {
        if (!$this->nonemptyFile($path) || filesize($path) > self::MAX_INITIALIZATION_BYTES) {
            return null;
        }
        $bytes = (string) @file_get_contents($path);
        $box = [0, strlen($bytes)];
        foreach (['moov', 'trak', 'mdia', 'minf', 'stbl', 'stsd'] as $type) {
            $box = $this->childBox($bytes, $type, $box[0], $box[1]);
            if ($box === null) {
                return null;
            }
        }
        $entry = $box[0] + 8;
        if ($entry + 8 > $box[1]) {
            return null;
        }
        $size = self::number($bytes, $entry, 4);
        $type = substr($bytes, $entry + 4, 4);
        $end = $entry + $size;
        if ($size < 86 || $end > $box[1] || !in_array($type, ['vvc1', 'vvi1'], true)) {
            return null;
        }
        $vvcc = $this->childBox($bytes, 'vvcC', $entry + 86, $end);

        return $vvcc === null ? null : $this->vvcCodecString($type, substr($bytes, $vvcc[0], $vvcc[1] - $vvcc[0]));
    }

    /** The ISO/IEC 14496-15 codec string of a VVC decoder configuration record. */
    private function vvcCodecString(string $fourcc, string $record): ?string
    {
        if (strlen($record) < 11 || (ord($record[4]) & 1) === 0) {
            return null;
        }
        $numBytes = ord($record[8]) & 0x3f;
        if ($numBytes < 1 || strlen($record) < 11 + $numBytes) {
            return null;
        }
        $profileAndTier = ord($record[9]);
        $profile = $profileAndTier >> 1;
        $tier = ($profileAndTier & 1) === 1 ? 'H' : 'L';
        $level = ord($record[10]);
        $constraints = rtrim(substr($record, 11, $numBytes), "\0");
        $prefix = sprintf('%s.%d.%s%d', $fourcc, $profile, $tier, $level);
        if ($constraints === '') {
            return $prefix . '.CA';
        }
        $encoded = '';
        $buffer = 0;
        $bits = 0;
        foreach (str_split($constraints) as $byte) {
            $buffer = ($buffer << 8) | ord($byte);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $encoded .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[($buffer >> $bits) & 0x1f];
            }
        }
        if ($bits > 0) {
            $encoded .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[($buffer << (5 - $bits)) & 0x1f];
        }

        return $prefix . '.C' . $encoded;
    }

    /**
     * The payload start and end of the first box of the type among the boxes in the range.
     *
     * @return array{int, int}|null
     */
    private function childBox(string $bytes, string $type, int $start, int $end): ?array
    {
        for ($offset = $start; $offset + 8 <= $end;) {
            $length = self::number($bytes, $offset, 4);
            if ($length < 8 || $length > $end - $offset) {
                return null;
            }
            if (substr($bytes, $offset + 4, 4) === $type) {
                return [$offset + 8, $offset + $length];
            }
            $offset += $length;
        }

        return null;
    }

    /** The objectTypeIndication of an ES descriptor's decoder configuration descriptor (ISO/IEC 14496-1). */
    private function decoderObjectType(string $descriptors): ?int
    {
        $es = $this->descriptorBody($descriptors, 0x03, 0);
        if ($es === null) {
            return null;
        }
        // ES_ID and flags, then the fields the flags announce: a dependency's ES_ID, a URL, an OCR ES_ID.
        $flags = ord($descriptors[$es + 2] ?? "\0");
        $offset = $es + 3 + (($flags & 0x80) !== 0 ? 2 : 0);
        if (($flags & 0x40) !== 0) {
            $offset += 1 + ord($descriptors[$offset] ?? "\0");
        }
        $decoder = $this->descriptorBody($descriptors, 0x04, $offset + (($flags & 0x20) !== 0 ? 2 : 0));

        return $decoder === null || !isset($descriptors[$decoder]) ? null : ord($descriptors[$decoder]);
    }

    /** Where the body of the descriptor with the tag at the offset starts, past its one to four length bytes. */
    private function descriptorBody(string $descriptors, int $tag, int $offset): ?int
    {
        if (ord($descriptors[$offset] ?? "\xff") !== $tag) {
            return null;
        }
        $length = $offset + 1;
        while ($length < $offset + 4 && (ord($descriptors[$length] ?? "\0") & 0x80) !== 0) {
            ++$length;
        }

        return $length + 1;
    }

    /** The big-endian unsigned integer of the bytes at the offset, or -1 past the end. */
    private static function number(string $bytes, int $offset, int $size): int
    {
        return strlen($bytes) < $offset + $size ? -1 : (int) (substr($bytes, $offset, $size) |> bin2hex(...) |> hexdec(...));
    }

    private function nonemptyFile(string $path): bool
    {
        clearstatcache(true, $path);
        return !is_link($path) && is_file($path) && filesize($path) > 0;
    }

    /** @param list<string> $required */
    private function completeFile(string $path, array $required): bool
    {
        if (!$this->nonemptyFile($path)) {
            return false;
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            return false;
        }
        try {
            $stat = fstat($stream);
            $offset = 0;
            $found = [];
            $boxes = 0;
            while ($stat !== false && $offset < $stat['size']) {
                if (++$boxes > 1024) {
                    return false;
                }
                $header = fread($stream, 8);
                if ($header === false || strlen($header) !== 8) {
                    return false;
                }
                $length = unpack('Nlength', substr($header, 0, 4));
                if ($length === false || $length['length'] < 8 || $length['length'] > $stat['size'] - $offset) {
                    return false;
                }
                $found[substr($header, 4, 4)] = true;
                $offset += $length['length'];
                if (fseek($stream, $offset) !== 0) {
                    return false;
                }
            }
            foreach ($required as $type) {
                if (!isset($found[$type])) {
                    return false;
                }
            }
            return true;
        } finally {
            fclose($stream);
        }
    }
}
