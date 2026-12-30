<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\ShowFolders;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ShowFoldersTest extends TestCase
{
    #[TestWith(['Season 2'])]
    #[TestWith(['Season 02'])]
    #[TestWith(['S02'])]
    #[TestWith(['Sæson 2'])]
    #[TestWith(['2. sæson'])]
    #[TestWith(['Staffel 2'])]
    #[TestWith(['Säsong 2'])]
    #[TestWith(['Sesong 2'])]
    #[TestWith(['Season 2 - The Coast'])]
    #[TestWith(['2'])]
    public function testASeasonFolderBelongsToTheShowAboveAndNumbersItsEpisodes(string $folder): void
    {
        self::assertSame('Harbour Talk', ShowFolders::showFolder("Harbour Talk/{$folder}"));

        $name = new ShowFolders()->episodeName("Harbour Talk/{$folder}/Harbour Talk - The Old Pier.mp3");
        self::assertSame(['The Old Pier', 2, null], [$name->title, $name->season, $name->number]);
    }

    #[TestWith(['', ''])]
    #[TestWith(['1984', '1984'])]
    #[TestWith(['5', '5'])]
    #[TestWith(['Season 1', ''])]
    #[TestWith(['Harbour Talk/2025', 'Harbour Talk'])]
    #[TestWith(['Coast Radio/Harbour Talk', 'Coast Radio/Harbour Talk'])]
    #[TestWith(['Coast Radio/Harbour Talk/2025/Season 1', 'Coast Radio/Harbour Talk'])]
    #[TestWith(['Coast Radio/Seasonal', 'Coast Radio/Seasonal'])]
    public function testTheFolderOfAShow(string $folder, string $show): void
    {
        self::assertSame($show, ShowFolders::showFolder($folder));
    }

    public function testTheNameOfAFileSaysMoreThanItsFolder(): void
    {
        $name = new ShowFolders()->episodeName('Harbour Talk/Season 1/2026-03-01 - S03E04 - The Old Pier.mp3');

        self::assertSame(['The Old Pier', '2026-03-01', 3, 4], [$name->title, $name->date?->format('Y-m-d'), $name->season, $name->number]);
        self::assertSame('The Old Pier', new ShowFolders()->episodeName('The Old Pier.mp3')->title);
    }
}
