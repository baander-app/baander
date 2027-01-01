<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\SpokenAudio;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\Filesystem\LibraryMediaFiles;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\PreparedEpisodes;
use App\SpokenAudio\Application\DTO\ReadAudioFile;
use App\SpokenAudio\Application\Service\EpisodeFiling;
use App\SpokenAudio\Application\Service\EpisodeNews;
use App\SpokenAudio\Application\Service\FileRecognition;
use App\SpokenAudio\Application\Service\ShowDescription;
use App\SpokenAudio\Application\Service\ShowPlacement;
use App\SpokenAudio\Domain\Service\EpisodeDescriber;
use App\SpokenAudio\Domain\Service\FileMatching;
use App\SpokenAudio\Domain\Service\ShowDescriber;
use App\SpokenAudio\Domain\Service\ShowFolders;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Infrastructure\Doctrine\EpisodeNewsStore;
use App\SpokenAudio\Infrastructure\Doctrine\Repository\PodcastRepository;
use App\Tests\Fixtures\Party\PartyCreationRace;
use Doctrine\ORM\EntityManager;
use ReflectionClass;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

/** Files an episode with the production services, as an import does after it has read the file. */
final class PodcastFilingRace
{
    public const string ROOT = '/media/podcasts/';

    /**
     * Files a new episode, whose digest is its path.
     *
     * @param (callable(): void)|null $beforeCommit
     */
    public static function file(EntityManager $manager, Uuid $libraryId, string $path, ?callable $beforeCommit = null): void
    {
        $read = new ReadAudioFile(new AudioFileContents(AudioCondition::Readable, "audio {$path}", 60_000));
        $file = new PreparedAudioFile(new DiscoveredFile(self::ROOT . $path, $path, 'mp3', 1000, 1_772_323_200, "hash {$path}"), $read);

        self::import($manager, $libraryId, dirname($path), static fn (): array => [$file, []], $beforeCommit);
    }

    /** Files a known episode under its new name, as the import of a renamed folder does. */
    public static function move(EntityManager $manager, Uuid $libraryId, string $from, string $to): void
    {
        self::import($manager, $libraryId, dirname($to), static function (PodcastRepository $podcasts) use ($libraryId, $from, $to): array {
            [$known] = $podcasts->findFilesLike($libraryId, [self::ROOT . $from]);

            return [new PreparedAudioFile(new DiscoveredFile(self::ROOT . $to, $to, 'mp3', 1000, 0, $known->getHash())), [self::ROOT . $from]];
        });
    }

    /**
     * @param callable(PodcastRepository): array{PreparedAudioFile, list<string>} $prepare      the file, and the paths that its audio left
     * @param (callable(): void)|null                                             $beforeCommit
     */
    private static function import(EntityManager $manager, Uuid $libraryId, string $folder, callable $prepare, ?callable $beforeCommit = null): void
    {
        $podcasts = new PodcastRepository($manager);
        // The filing asks the file index alone, so nothing else of the library's files is built.
        $files = new ReflectionClass(LibraryMediaFiles::class)->newInstanceWithoutConstructor();
        new ReflectionClass(LibraryMediaFiles::class)->getProperty('fileIndex')->setValue($files, new LibraryFileIndexRepository($manager));
        $describer = new ShowDescriber();
        $filing = new EpisodeFiling(
            $podcasts,
            new FileRecognition($files, new FileMatching()),
            new ShowFolders(),
            new EpisodeDescriber(),
            new ShowPlacement($podcasts, $files, $describer),
            new ShowDescription($podcasts, $describer),
            new EpisodeNews(new EpisodeNewsStore($manager->getConnection()), self::everything(), new EventDispatcher(), new NativeClock()),
            new NativeClock(),
        );

        PartyCreationRace::transaction($manager, $beforeCommit)->run(static function () use ($podcasts, $filing, $libraryId, $folder, $prepare): void {
            $podcasts->lockLibrary($libraryId);
            [$file, $leftPaths] = $prepare($podcasts);
            $filing->import($libraryId, new PreparedEpisodes(rtrim(self::ROOT, '/'), $folder, $folder, new ShowFacts(), [$file], $leftPaths));
        });
    }

    private static function everything(): LibraryReadScopeProviderInterface
    {
        return new class () implements LibraryReadScopeProviderInterface {
            public function forUser(Uuid $userId): LibraryReadScope
            {
                return LibraryReadScope::unrestricted();
            }

            public function current(): LibraryReadScope
            {
                return LibraryReadScope::unrestricted();
            }
        };
    }
}
