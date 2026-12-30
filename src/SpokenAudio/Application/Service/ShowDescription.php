<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\Service\NameReading;
use App\SpokenAudio\Domain\Service\ShowDescriber;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;

/** Keeps what a show says of itself in step with its episodes. The caller holds the library's lock in an open transaction. */
final readonly class ShowDescription
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private ShowDescriber $describer,
    ) {}

    /**
     * @param ShowFacts $described  what the files in the show's folder say
     * @param ?string   $folderName which names a show that nothing else names; null takes that of the stored folder
     */
    public function renew(PodcastShow $show, ShowFacts $described, ?string $folderName = null): void
    {
        $survey = $this->podcasts->survey($show->getId());
        // A show whose episodes are gone keeps its name until they return.
        if ($survey->episodes === 0) {
            return;
        }
        $folder = $show->getFolder() ?? '';
        $name = $folderName ?? ($folder === '' ? (string) $show->getFacts()->title : NameReading::folderTitle($folder));
        if ($show->describe($this->describer->describe($described, $survey, $name), $described)) {
            $this->podcasts->saveShow($show);
        }
    }
}
