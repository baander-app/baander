<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Service;

use App\Shared\Domain\ValueObject\SubtitleLanguage;
use App\UserPreference\Domain\Model\SubtitleCandidate;
use App\UserPreference\Domain\Model\SubtitleChoice;
use App\UserPreference\Domain\Model\SubtitleResolution;

final class SubtitleResolver
{
    /** @param list<SubtitleCandidate> $tracks */
    public function resolve(?SubtitleChoice $remembered, string $language, bool $forcedOnly, array $tracks): SubtitleResolution
    {
        if ($remembered?->mode === 'off') {
            return new SubtitleResolution($remembered, null, 'series');
        }
        if ($remembered !== null) {
            $selected = $this->matching($tracks, $remembered->language ?? 'und', $remembered->forced, $remembered->sdh, $remembered->title);
            if ($selected !== null) {
                return new SubtitleResolution($remembered, $selected->key, 'series');
            }
            if ($remembered->sdh === true) {
                $selected = $this->matching($tracks, $remembered->language ?? 'und', $remembered->forced, false, $remembered->title);
                if ($selected !== null) {
                    return new SubtitleResolution($remembered, $selected->key, 'series_substitute');
                }
            }
        }
        if ($language === 'off') {
            return new SubtitleResolution($remembered, null, 'account');
        }
        if ($language === 'source') {
            $firstForced = null;
            foreach ($tracks as $track) {
                if ($forcedOnly && !$track->forced) {
                    continue;
                }
                if ($track->isDefault) {
                    return new SubtitleResolution($remembered, $track->key, 'source');
                }
                if ($forcedOnly) {
                    $firstForced ??= $track;
                }
            }
            return new SubtitleResolution($remembered, $firstForced?->key, 'source');
        }
        $selected = $this->matching($tracks, SubtitleLanguage::normalize($language), $forcedOnly ? true : null, null, null);
        return new SubtitleResolution($remembered, $selected?->key, 'account');
    }

    /** @param list<SubtitleCandidate> $tracks */
    private function matching(array $tracks, string $language, ?bool $forced, ?bool $sdh, ?string $title): ?SubtitleCandidate
    {
        $best = null;
        $bestRank = -1;
        $primary = explode('-', $language)[0];
        foreach ($tracks as $track) {
            if (explode('-', $track->language)[0] !== $primary
                || ($forced !== null && $forced !== $track->forced)
                || ($sdh !== null && $sdh !== $track->sdh)) {
                continue;
            }
            $rank = ($track->language === $language ? 4 : 0)
                + ($title !== null && $title === $track->title ? 2 : 0)
                + ($track->isDefault ? 1 : 0);
            if ($rank > $bestRank) {
                $best = $track;
                $bestRank = $rank;
            }
        }
        return $best;
    }
}
