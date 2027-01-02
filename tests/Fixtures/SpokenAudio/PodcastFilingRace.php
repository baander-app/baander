<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\SpokenAudio;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\KeptLibraryFilesInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\Filesystem\LibraryMediaFiles;
use App\Media\Infrastructure\Storage\FlysystemStorage;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\PreparedEpisodes;
use App\SpokenAudio\Application\DTO\ReadAudioFile;
use App\SpokenAudio\Application\Service\CoverImages;
use App\SpokenAudio\Application\Service\EpisodeFiling;
use App\SpokenAudio\Application\Service\EpisodeNews;
use App\SpokenAudio\Application\Service\FileRecognition;
use App\SpokenAudio\Application\Service\PodcastCovers;
use App\SpokenAudio\Application\Service\PodcastRemoval;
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
use App\SpokenAudio\Infrastructure\Doctrine\PodcastCoverStore;
use App\SpokenAudio\Infrastructure\Doctrine\PodcastFeedStore;
use App\SpokenAudio\Infrastructure\Doctrine\Repository\PodcastRepository;
use App\SpokenAudio\Infrastructure\EpisodeFiles;
use App\Tests\Fixtures\Catalog\MatchApplyRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Shared\Deletions;
use Doctrine\ORM\EntityManager;
use Psr\Log\NullLogger;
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

    /** Ends the subscription to a show whose episodes have neither files nor pictures. */
    public static function end(EntityManager $manager, Uuid $libraryId, Uuid $showId): void
    {
        $covers = new ReflectionClass(PodcastCovers::class)->newInstanceWithoutConstructor();
        new ReflectionClass(PodcastCovers::class)->getProperty('store')->setValue($covers, new PodcastCoverStore($manager));
        new ReflectionClass(PodcastCovers::class)->getProperty('covers')->setValue(
            $covers,
            new CoverImages(new FlysystemStorage(sys_get_temp_dir() . '/no-pictures'), MatchApplyRace::services($manager, null)['images'], new NullLogger()),
        );

        new PodcastRemoval(
            new PodcastRepository($manager),
            new PodcastFeedStore($manager->getConnection()),
            new EpisodeFiles(new readonly class implements KeptLibraryFilesInterface {
                public function folder(Uuid $libraryId): string
                {
                    return sys_get_temp_dir() . '/no-episodes';
                }

                public function record(Uuid $libraryId, DiscoveredFile $file): void
                {
                }

                public function forget(Uuid $libraryId, array $paths): void
                {
                }
            }, new NativeClock()),
            $covers,
            Deletions::in(PartyCreationRace::transaction($manager, null), $manager->getConnection()),
            Deletions::inParts(),
            new NullLogger(),
        )->remove($libraryId, $showId);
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
