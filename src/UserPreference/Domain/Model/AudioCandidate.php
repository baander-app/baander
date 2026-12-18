<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Model;

use App\Shared\Domain\ValueObject\SubtitleLanguage;

final readonly class AudioCandidate
{
    public string $language;

    public function __construct(
        public string $key,
        string $language,
        public int $channels,
        public bool $commentary,
        public bool $isDefault,
        public ?string $title,
    ) {
        $this->language = SubtitleLanguage::normalize($language);
    }

    public function choice(): AudioChoice
    {
        return AudioChoice::track($this->language, $this->channels, $this->commentary);
    }
}
