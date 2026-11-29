<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Model;

use App\Shared\Domain\ValueObject\SubtitleLanguage;

final readonly class SubtitleCandidate
{
    public string $language;

    public function __construct(
        public string $key,
        string $language,
        public bool $forced,
        public bool $sdh,
        public bool $isDefault,
        public ?string $title,
    ) {
        $this->language = SubtitleLanguage::normalize($language);
    }

    public function choice(): SubtitleChoice
    {
        return SubtitleChoice::track($this->language, $this->forced, $this->sdh, $this->title);
    }
}
