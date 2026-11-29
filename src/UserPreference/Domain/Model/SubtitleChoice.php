<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Model;

use App\Shared\Domain\ValueObject\SubtitleLanguage;

final readonly class SubtitleChoice
{
    private function __construct(
        public string $mode,
        public ?string $language,
        public ?bool $forced,
        public ?bool $sdh,
        public ?string $title,
    ) {
    }

    public static function off(): self
    {
        return new self('off', null, null, null, null);
    }

    public static function track(string $language, bool $forced, bool $sdh, ?string $title): self
    {
        return new self('track', SubtitleLanguage::normalize($language), $forced, $sdh, $title);
    }

    public function equals(self $other): bool
    {
        return $this == $other;
    }
}
