<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recommendation;

use App\Recommendation\Application\Port\ComparedSongsInterface;
use DateTimeImmutable;

final class ComparedSongsInMemory implements ComparedSongsInterface
{
    /** @var list<DateTimeImmutable> the times a run asked for changes after */
    public array $askedSince = [];

    /**
     * @param array<string, list<string>>                            $genres every song by ID
     * @param array<string, array{album: string, sound: list<float>}> $sounds
     * @param list<string>                                           $changed
     * @param list<string>                                           $played
     * @param list<string>                                           $suggesting
     * @param list<string>                                           $unrelated
     * @param list<string>                                           $missing
     */
    public function __construct(
        private readonly array $genres = [],
        private readonly array $sounds = [],
        private readonly array $changed = [],
        private readonly array $played = [],
        private readonly array $suggesting = [],
        private readonly array $unrelated = [],
        private readonly array $missing = [],
    ) {
    }

    public function all(): array
    {
        return array_map(strval(...), array_keys($this->genres));
    }

    public function changedSince(DateTimeImmutable $since): array
    {
        $this->askedSince[] = $since;

        return $this->changed;
    }

    public function unrelated(int $version): array
    {
        return $this->unrelated;
    }

    public function playedSince(DateTimeImmutable $since): array
    {
        return $this->played;
    }

    public function suggesting(array $songs): array
    {
        return $songs === [] ? [] : $this->suggesting;
    }

    public function missing(): array
    {
        return $this->missing;
    }

    public function genres(): iterable
    {
        return $this->genres;
    }

    public function sounds(int $version): iterable
    {
        return $this->sounds;
    }
}
