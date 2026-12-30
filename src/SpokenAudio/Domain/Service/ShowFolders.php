<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\ValueObject\EpisodeName;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;

/** Decides which folder is the show of an episode. Subfolders that name a season, a number or a year belong to the show above. */
final readonly class ShowFolders
{
    private const string SEASON_FOLDER = '~^(?:(?:' . NameReading::SEASON . ')[\s.#-]*(?<number>\d{1,4})|(?<number>\d{1,4})[\s.]*(?:' . NameReading::SEASON . '))'
        . '(?=$|\s*[-–—:,.(\[])~iuDJ';

    private const string NUMBERED_FOLDER = '~^\d{1,4}$~D';

    public function __construct(private EpisodeNameParser $nameParser = new EpisodeNameParser()) {}

    /**
     * The folder of the show whose episodes lie in the given one, or in a season of it.
     *
     * @param string $folder below the library's folder, empty for that folder itself
     */
    public static function showFolder(string $folder): string
    {
        while (self::seasonOf($folder) !== null) {
            $folder = SpokenAudioFile::folderAbove($folder);
        }

        return $folder;
    }

    /**
     * What the name of an episode's file says of it. The season is that of its folder when the name states none.
     *
     * @param string $relativePath below the library's folder
     */
    public function episodeName(string $relativePath): EpisodeName
    {
        $file = new SpokenAudioFile($relativePath);
        $show = self::showFolder($file->folder());
        $name = NameReading::readable($file->stem()) === ''
            ? new EpisodeName(NameReading::fileTitle($relativePath))
            : $this->nameParser->parse($file->stem(), $show === '' ? null : NameReading::lastFolder($show));

        return $name->inSeason(self::seasonOf($file->folder()));
    }

    private static function seasonOf(string $folder): ?int
    {
        $name = NameReading::lastFolder($folder);
        if (preg_match(self::SEASON_FOLDER, $name, $match, PREG_UNMATCHED_AS_NULL) === 1) {
            return (int) $match['number'];
        }

        // Directly below the library's folder a number is the name of a show.
        return SpokenAudioFile::folderAbove($folder) !== '' && preg_match(self::NUMBERED_FOLDER, $name) === 1 ? (int) $name : null;
    }
}
