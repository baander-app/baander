<?php

declare(strict_types=1);

namespace App\Transcode\Domain\ValueObject;

final readonly class PresentationSelection implements \JsonSerializable
{
    public function __construct(
        public string $mode,
        public string $sourceHash,
        public ?int $videoStreamIndex,
        public ?int $audioStreamIndex,
        public string $outputContainer,
        public ?string $encodingFingerprint = null,
        public int $audioOffsetMs = 0,
        public ?string $selectedSubtitleKey = null,
        public ?string $subtitleRevision = null,
        public int $subtitleOffsetMs = 0,
        /** A copy that keeps its source audio for a destination that passes it through, instead of converting it. */
        public bool $audioPassthrough = false,
    ) {
        if (
            !in_array($mode, ['copy', 'encode'], true) || $sourceHash === '' || $outputContainer === ''
            || ($videoStreamIndex === null && $audioStreamIndex === null)
            || ($videoStreamIndex !== null && $videoStreamIndex < 0)
            || ($audioStreamIndex !== null && $audioStreamIndex < 0)
            || ($mode === 'encode' && ($encodingFingerprint === null || $encodingFingerprint === ''))
            || $audioOffsetMs < -10000 || $audioOffsetMs > 10000
            || ($audioOffsetMs !== 0 && ($mode !== 'encode' || $audioStreamIndex === null))
            || ($mode === 'copy' && ($encodingFingerprint !== null || $selectedSubtitleKey !== null))
            || (($selectedSubtitleKey === null) !== ($subtitleRevision === null))
            || $subtitleOffsetMs < -10000 || $subtitleOffsetMs > 10000
            || ($selectedSubtitleKey === null && $subtitleOffsetMs !== 0)
            || ($audioPassthrough && ($mode !== 'copy' || $audioStreamIndex === null))
        ) {
            throw new \InvalidArgumentException('Invalid media presentation selection.');
        }
    }

    public function canonicalKey(): string
    {
        return json_encode($this->jsonSerialize(), JSON_THROW_ON_ERROR)
            |> (static fn(string $json): string => hash('xxh128', $json));
    }

    /**
     * The passthrough flag is present only when set, so a selection that converts its audio keeps the
     * serialization, and so the canonical key, its stored jobs and generations were recorded under.
     *
     * @return array{mode: string, sourceHash: string, videoStreamIndex: ?int, audioStreamIndex: ?int, outputContainer: string, encodingFingerprint: ?string, audioOffsetMs: int, selectedSubtitleKey: ?string, subtitleRevision: ?string, subtitleOffsetMs: int, audioPassthrough?: true}
     */
    public function jsonSerialize(): array
    {
        return [
            'mode' => $this->mode,
            'sourceHash' => $this->sourceHash,
            'videoStreamIndex' => $this->videoStreamIndex,
            'audioStreamIndex' => $this->audioStreamIndex,
            'outputContainer' => $this->outputContainer,
            'encodingFingerprint' => $this->encodingFingerprint,
            'audioOffsetMs' => $this->audioOffsetMs,
            'selectedSubtitleKey' => $this->selectedSubtitleKey,
            'subtitleRevision' => $this->subtitleRevision,
            'subtitleOffsetMs' => $this->subtitleOffsetMs,
            ...($this->audioPassthrough ? ['audioPassthrough' => true] : []),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $mode = $data['mode'] ?? null;
        $hash = $data['sourceHash'] ?? null;
        $video = $data['videoStreamIndex'] ?? null;
        $audio = $data['audioStreamIndex'] ?? null;
        $container = $data['outputContainer'] ?? null;
        $fingerprint = $data['encodingFingerprint'] ?? null;
        $offset = array_key_exists('audioOffsetMs', $data) ? $data['audioOffsetMs'] : 0;
        if (
            !is_int($offset) || !is_string($mode) || !is_string($hash) || !is_string($container)
            || ($video !== null && !is_int($video)) || ($audio !== null && !is_int($audio))
            || ($fingerprint !== null && !is_string($fingerprint))
            || (isset($data['selectedSubtitleKey']) && !is_string($data['selectedSubtitleKey']))
            || (isset($data['subtitleRevision']) && !is_string($data['subtitleRevision']))
            || (isset($data['subtitleOffsetMs']) && !is_int($data['subtitleOffsetMs']))
            || (isset($data['audioPassthrough']) && $data['audioPassthrough'] !== true)
        ) {
            throw new \InvalidArgumentException('Invalid persisted media presentation selection.');
        }
        return new self($mode, $hash, $video, $audio, $container, $fingerprint, $offset, $data['selectedSubtitleKey'] ?? null, $data['subtitleRevision'] ?? null, $data['subtitleOffsetMs'] ?? 0, isset($data['audioPassthrough']));
    }
}
