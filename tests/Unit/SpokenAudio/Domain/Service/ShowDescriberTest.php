<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\ShowDescriber;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Domain\ValueObject\ShowSurvey;
use PHPUnit\Framework\TestCase;

final class ShowDescriberTest extends TestCase
{
    public function testAShowIsWhatMostOfItsEpisodesCarry(): void
    {
        $survey = new ShowSurvey(episodes: 5, album: ['Harbour Talk', 3], author: ['Nora Ellis', 5], feedUrl: ['https://baander.app/feeds/harbour', 1]);

        self::assertEquals(new ShowFacts('Harbour Talk', 'Nora Ellis', feedUrl: 'https://baander.app/feeds/harbour'), new ShowDescriber()->describe(new ShowFacts(), $survey, 'harbour'));
    }

    /** Some publishers number the album, as in "Harbour Talk No. 12". */
    public function testAnAlbumOfHalfTheEpisodesOrFewerDoesNotNameTheShow(): void
    {
        $survey = new ShowSurvey(episodes: 4, album: ['Harbour Talk No. 12', 2], author: ['Guest', 2]);

        self::assertEquals(new ShowFacts('Harbour'), new ShowDescriber()->describe(new ShowFacts(), $survey, 'Harbour'));
    }

    public function testTheFilesInTheFolderComeFirstAndALongAddressIsLeftOut(): void
    {
        $survey = new ShowSurvey(episodes: 1, album: ['Of the tag', 1], author: ['Nora Ellis', 1], feedUrl: ['https://baander.app/' . str_repeat('a', 2000), 1]);

        self::assertEquals(new ShowFacts('Beside', 'Nora Ellis', 'Boats.'), new ShowDescriber()->describe(new ShowFacts('Beside', description: 'Boats.'), $survey, 'Harbour'));
    }
}
