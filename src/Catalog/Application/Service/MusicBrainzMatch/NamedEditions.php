<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service\MusicBrainzMatch;

use App\Catalog\Application\Query\MusicBrainzMatch\MatchEvidence;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The releases of a search that the album's files or its title name, and by what. */
#[Exclude]
final readonly class NamedEditions
{
    /**
     * @param list<string> $releaseIds
     * @param list<string> $unnumbered the releases that may have the catalogue number too, since MusicBrainz lists none for them
     */
    public function __construct(
        private array $releaseIds,
        private MatchEvidence $evidence,
        private array $unnumbered = [],
    ) {
    }

    public function include(string $releaseId): bool
    {
        return in_array($releaseId, $this->releaseIds, true);
    }

    /** Whether the release may be the one meant although nothing names it. */
    public function leaveOpen(string $releaseId): bool
    {
        return in_array($releaseId, $this->unnumbered, true);
    }

    public function evidenceOf(string $releaseId): ?MatchEvidence
    {
        return $this->include($releaseId) ? $this->evidence : null;
    }
}
