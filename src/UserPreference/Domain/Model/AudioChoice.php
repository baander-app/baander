<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Model;

use App\Shared\Domain\ValueObject\SubtitleLanguage;

final readonly class AudioChoice
{
    private function __construct(
        public string $language,
        public int $channels,
        public bool $commentary,
    ) {
    }

    public static function track(string $language, int $channels, bool $commentary): self
    {
        if ($channels < 1) {
            throw new \InvalidArgumentException('An audio track must have at least one channel.');
        }
        return new self(SubtitleLanguage::normalize($language), $channels, $commentary);
    }

    public function equals(self $other): bool
    {
        return $this == $other;
    }
}
