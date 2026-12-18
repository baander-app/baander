<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Service;

use App\UserPreference\Domain\Model\AudioCandidate;
use App\UserPreference\Domain\Model\AudioChoice;
use App\UserPreference\Domain\Model\AudioResolution;

final class AudioResolver
{
    /** @param list<AudioCandidate> $tracks */
    public function resolve(?AudioChoice $remembered, array $tracks): AudioResolution
    {
        if ($remembered !== null) {
            $selected = $this->matching($tracks, $remembered);
            if ($selected !== null) {
                return new AudioResolution($remembered, $selected->key, 'series');
            }
        }
        $source = $this->sourceDefault($tracks, $remembered->commentary ?? false);
        return new AudioResolution($remembered, $source?->key, 'source');
    }

    /** @param list<AudioCandidate> $tracks */
    private function matching(array $tracks, AudioChoice $choice): ?AudioCandidate
    {
        $best = null;
        $bestRank = null;
        $primary = explode('-', $choice->language)[0];
        foreach ($tracks as $track) {
            if (explode('-', $track->language)[0] !== $primary
                || $track->commentary !== $choice->commentary) {
                continue;
            }
            $rank = [$track->channels, $track->language === $choice->language, $track->isDefault];
            if ($bestRank === null || $rank > $bestRank) {
                $best = $track;
                $bestRank = $rank;
            }
        }
        return $best;
    }

    /** @param list<AudioCandidate> $tracks */
    private function sourceDefault(array $tracks, bool $commentaryAllowed): ?AudioCandidate
    {
        $first = null;
        foreach ($tracks as $track) {
            if (!$commentaryAllowed && $track->commentary) {
                continue;
            }
            if ($track->isDefault) {
                return $track;
            }
            $first ??= $track;
        }
        return $first;
    }
}
