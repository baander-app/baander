<?php

declare(strict_types=1);

namespace App\Session\Domain\Model\Playback;

use App\Shared\Domain\Model\PublicId;
use InvalidArgumentException;

final readonly class PlaybackMedia
{
    /** A spoken item is a book or a podcast episode, whatever number of files it has. */
    public const array KINDS = ['song', 'video', 'spoken'];

    public function __construct(
        public string $kind,
        public PublicId $publicId,
        public ?PlaybackViewingContext $viewing = null,
        public ?string $selectedSubtitleKey = null,
        public ?string $selectedSubtitleRevision = null,
        public int $subtitleOffsetMs = 0,
    ) {
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Unsupported playback media kind.');
        }
        if (abs($subtitleOffsetMs) > 10000 || ($kind !== 'video' && $subtitleOffsetMs !== 0)) {
            throw new InvalidArgumentException('Subtitle offset must be within ten seconds on a video.');
        }
        if ($selectedSubtitleKey !== null && (
            $kind !== 'video'
            || preg_match('/^(off|s[0-9]+|x[a-f0-9]{32})$/D', $selectedSubtitleKey) !== 1
        )) {
            throw new InvalidArgumentException('Invalid video subtitle selection.');
        }
        if ($selectedSubtitleRevision !== null && ($selectedSubtitleKey === null || $selectedSubtitleKey === 'off')) {
            throw new InvalidArgumentException('A subtitle revision requires a selected track.');
        }
        if ($viewing !== null && $kind !== 'video') {
            throw new InvalidArgumentException('Only video playback may carry a viewing context.');
        }
    }

    public static function fromInput(mixed $media): ?self
    {
        if ($media === null) {
            return null;
        }
        if (!is_array($media) || !in_array($media['kind'] ?? null, self::KINDS, true) || !is_string($media['publicId'] ?? null)) {
            throw new InvalidArgumentException('Media requires a kind and a public identity.');
        }
        return self::fromArray($media);
    }

    /** @param array<string, mixed> $media */
    public static function fromArray(array $media): self
    {
        if (!is_string($media['kind'] ?? null) || !is_string($media['publicId'] ?? null)) {
            throw new InvalidArgumentException('Media requires a kind and a public identity.');
        }
        foreach (['selectedSubtitleKey', 'selectedSubtitleRevision'] as $field) {
            if (isset($media[$field]) && !is_string($media[$field])) {
                throw new InvalidArgumentException('Subtitle selection fields must be strings.');
            }
        }
        if (isset($media['subtitleOffsetMs']) && !is_int($media['subtitleOffsetMs'])) {
            throw new InvalidArgumentException('Subtitle offset must be an integer.');
        }
        $viewing = null;
        if (array_key_exists('viewing', $media)) {
            if (!is_array($media['viewing'])) {
                throw new InvalidArgumentException('Playback viewing context must be an object.');
            }
            $viewing = PlaybackViewingContext::fromArray($media['viewing']);
        }

        return new self(
            $media['kind'],
            PublicId::fromString($media['publicId']),
            $viewing,
            $media['selectedSubtitleKey'] ?? null,
            $media['selectedSubtitleRevision'] ?? null,
            $media['subtitleOffsetMs'] ?? 0,
        );
    }

    public function matches(?self $other): bool
    {
        return $other !== null && $this->kind === $other->kind && $this->publicId->toString() === $other->publicId->toString();
    }

    /** @return array{kind:string,publicId:string,viewing?:array{titleKind:string,titleId:string},selectedSubtitleKey?:string,selectedSubtitleRevision?:string,subtitleOffsetMs?:int} */
    public function toArray(): array
    {
        $media = ['kind' => $this->kind, 'publicId' => $this->publicId->toString()];
        if ($this->viewing !== null) {
            $media['viewing'] = $this->viewing->toArray();
        }

        if ($this->selectedSubtitleKey !== null) {
            $media['selectedSubtitleKey'] = $this->selectedSubtitleKey;
        }
        if ($this->selectedSubtitleRevision !== null) {
            $media['selectedSubtitleRevision'] = $this->selectedSubtitleRevision;
        }

        if ($this->subtitleOffsetMs !== 0) {
            $media['subtitleOffsetMs'] = $this->subtitleOffsetMs;
        }
        return $media;
    }
}
