<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Domain\ValueObject\ShowSurvey;

/** Decides what a show is: from the files beside its episodes, then from what most episodes carry, then from its folder. */
final readonly class ShowDescriber
{
    /** @param string $folderName of the show, or of the library for episodes that lie in its own folder */
    public function describe(ShowFacts $described, ShowSurvey $survey, string $folderName): ShowFacts
    {
        // A tag that numbers the show, as "Harbour Talk No. 12", is another one in each episode.
        $most = static fn (?array $value): ?string => $value !== null && 2 * $value[1] > $survey->episodes ? $value[0] : null;

        return $described
            ->withoutFeed($survey->feedUrl[0] ?? null)
            ->completedFrom(new ShowFacts($most($survey->album), $most($survey->author), feedUrl: $survey->feedUrl[0] ?? null))
            ->completedFrom(new ShowFacts($folderName))
            ->cut();
    }
}
