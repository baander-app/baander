<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recommendation\Application;

use App\Activity\Application\Port\ActivityPortInterface;
use App\Recommendation\Application\Command\DeleteGeneratedRecommendationsBySourceCommand;
use App\Recommendation\Application\Command\DeleteGeneratedRecommendationsOfSongsCommand;
use App\Recommendation\Application\Command\GenerateRecommendationsCommand;
use App\Recommendation\Application\Command\SaveRecommendationCommand;
use App\Recommendation\Application\CommandHandler\GenerateRecommendationsHandler;
use App\Recommendation\Application\DTO\RecommendationGenerationResult;
use App\Recommendation\Application\Message\MeasureSongSoundsMessage;
use App\Recommendation\Application\Port\ComparedSongsInterface;
use App\Recommendation\Domain\Model\RecommendationJob;
use App\Recommendation\Domain\Service\CollaborativeFilteringCalculator;
use App\Recommendation\Domain\Sound\SoundMeasure;
use App\Recommendation\Domain\ValueObject\RecommendationJobStatus;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Recommendation\ComparedSongsInMemory;
use App\Tests\Unit\Recommendation\InMemoryRecommendationJobs;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/** What a generation run writes for which songs. */
final class GeneratedRelationsTest extends TestCase
{
    /** @var array<string, array<string, array<string, float>>> the stored scores by strategy, source and target */
    private array $stored = [];

    /** @var list<MeasureSongSoundsMessage> */
    private array $rounds = [];

    private InMemoryRecommendationJobs $jobs;

    protected function setUp(): void
    {
        $this->jobs = new InMemoryRecommendationJobs();
    }

    public function testAFullRunRelatesSongsBySoundByGenreAndByPlays(): void
    {
        $result = $this->generate(new ComparedSongsInMemory(
            genres: ['a' => ['Rock'], 'b' => ['Rock'], 'c' => [], 'd' => ['Jazz']],
            sounds: ['a' => self::sound('one', 0.0), 'c' => self::sound('two', 0.5), 'd' => self::sound('three', 9.0)],
        ), 'full', ['member' => ['a' => 3, 'd' => 1]]);

        self::assertSame(['a' => ['c'], 'c' => ['a']], array_map(array_keys(...), $this->stored['content']));
        self::assertSame(['a' => ['b'], 'b' => ['a']], array_map(array_keys(...), $this->stored['genre']));
        self::assertSame(['a' => ['d'], 'd' => ['a']], array_map(array_keys(...), $this->stored['collaborative']));
        self::assertSame(['collaborative' => 2, 'content' => 2, 'genre' => 2], $result->counts);
    }

    public function testALibraryOfOneGenreGetsFifteenRowsPerSong(): void
    {
        $songs = array_map(static fn (int $number): string => 'song ' . $number, range(1, 200));

        $this->generate(new ComparedSongsInMemory(genres: array_fill_keys($songs, ['Rock'])), 'full');

        self::assertCount(200, $this->stored['genre']);
        self::assertSame(array_fill_keys($songs, 15), array_map(count(...), $this->stored['genre']));
    }

    public function testTheFirstIncrementalRunRelatesEverySong(): void
    {
        $songs = new ComparedSongsInMemory(genres: ['a' => ['Rock'], 'b' => ['Rock']]);

        $this->generate($songs, 'incremental');

        self::assertSame(['a', 'b'], array_keys($this->stored['genre']));
        self::assertSame([], $songs->askedSince);
    }

    public function testALaterIncrementalRunTakesTheChangedSongsAndThoseRelatedToThem(): void
    {
        $genres = ['new' => ['Rock'], 'rock' => ['Rock'], 'alike' => ['Jazz'], 'played' => ['Folk'], 'folk' => ['Folk'], 'names it' => ['Pop'], 'pop' => ['Pop'], 'tagged late' => ['Soul'], 'soul' => ['Soul']]
            + array_fill_keys(['six', 'seven', 'eight', 'nine', 'ten', 'eleven'], []);
        $sounds = ['new' => self::sound('one', 0.0), 'alike' => self::sound('two', 0.5), 'rock' => self::sound('three', 9.0)];
        $this->generate(new ComparedSongsInMemory($genres, $sounds), 'full');
        $before = $this->stored;
        $this->stored['genre']['pop'] = $this->stored['genre']['folk'] = ['untouched' => 1.0];
        $this->stored['genre']['names it'] = ['new' => 1.0];

        $songs = new ComparedSongsInMemory($genres, $sounds, changed: ['new'], played: ['played'], suggesting: ['names it'], unrelated: ['tagged late']);
        $result = $this->generate($songs, 'incremental');

        $started = array_values($this->jobs->jobs)[0]->getStartedAt();
        self::assertEquals([$started?->modify('-10 minutes')], $songs->askedSince);
        self::assertSame(['untouched' => 1.0], $this->stored['genre']['pop']);
        self::assertSame(['untouched' => 1.0], $this->stored['genre']['folk']);
        self::assertSame($before['genre']['names it'], $this->stored['genre']['names it']);
        self::assertSame(['rock'], array_keys($this->stored['genre']['new']));
        self::assertSame(['new'], array_keys($this->stored['content']['alike']));
        self::assertSame(['tagged late'], array_keys($this->stored['genre']['soul']));
        // The changed song, the two it is related to, the one that names it, the played one, and the two of the late tag.
        self::assertSame(7, $this->job($result)->getTotalSongs());
    }

    public function testARunForgetsSongsThatAreGoneAndFindsOthersForThoseThatSuggestedThem(): void
    {
        $genres = array_fill_keys(['a', 'b', 'c'], ['Rock']) + array_fill_keys(['d', 'e', 'f', 'g', 'h', 'i', 'j', 'k'], []);
        $this->generate(new ComparedSongsInMemory($genres), 'full');
        $this->stored['genre'] = ['a' => ['gone' => 1.0], 'gone' => ['a' => 1.0], 'b' => ['untouched' => 1.0]];

        $result = $this->generate(new ComparedSongsInMemory($genres, suggesting: ['a', 'gone'], missing: ['gone']), 'incremental');

        self::assertEqualsCanonicalizing(['b', 'c'], array_keys($this->stored['genre']['a']));
        self::assertSame(['untouched' => 1.0], $this->stored['genre']['b']);
        self::assertArrayNotHasKey('gone', $this->stored['genre']);
        self::assertSame(1, $this->job($result)->getTotalSongs());
    }

    /** The next run then finds them again, and with them the songs that need other suggestions. */
    public function testARunThatIsCancelledLeavesTheSongsThatAreGone(): void
    {
        $this->jobs->onSave = function (RecommendationJob $job): void {
            if ($job->getCurrentStrategy() === 'content') {
                $this->jobs->storedStatus[$job->getId()->toString()] = RecommendationJobStatus::Cancelled;
            }
        };
        $this->stored['genre'] = ['a' => ['gone' => 1.0]];

        $this->generate(new ComparedSongsInMemory(['a' => ['Rock'], 'b' => ['Rock']], missing: ['gone']), 'full');

        self::assertSame(['a' => ['gone' => 1.0]], $this->stored['genre']);
    }

    public function testAnIncrementalRunAfterMuchChangedTakesEverySong(): void
    {
        $songs = array_map(static fn (int $number): string => 'song ' . $number, range(1, 20));
        $genres = array_fill_keys($songs, ['Rock']);
        $this->generate(new ComparedSongsInMemory($genres), 'full');

        $result = $this->generate(new ComparedSongsInMemory($genres, changed: ['song 1', 'song 2', 'song 3']), 'incremental');

        self::assertSame(20, $this->job($result)->getTotalSongs());
    }

    /** The start of the last run is where the next one looks from, and reading a large library takes minutes. */
    public function testARunIsInProgressBeforeItReadsTheSongs(): void
    {
        $songs = $this->createStub(ComparedSongsInterface::class);
        $songs->method('sounds')->willReturnCallback(function (): array {
            self::assertSame(RecommendationJobStatus::InProgress, array_values($this->jobs->storedStatus)[0]);

            return [];
        });

        self::assertSame('completed', $this->generate($songs, 'full')->status);
    }

    public function testARunReportsHowFarItIsAndStopsWithinAStrategyWhenItIsCancelled(): void
    {
        $songs = array_map(static fn (int $number): string => 'song ' . $number, range(1, 600));
        $progress = [];
        $this->jobs->onSave = function (RecommendationJob $job) use (&$progress): void {
            $progress[] = [$job->getCurrentStrategy(), $job->getCompletedSongs()];
            if ($job->getCurrentStrategy() === 'genre' && $job->getCompletedSongs() === 250) {
                $this->jobs->storedStatus[$job->getId()->toString()] = RecommendationJobStatus::Cancelled;
            }
        };

        $result = $this->generate(new ComparedSongsInMemory(genres: array_fill_keys($songs, ['Rock'])), 'full');

        self::assertSame('cancelled', $result->status);
        self::assertSame([['content', 0], ['content', 250], ['content', 500], ['genre', 0], ['genre', 250]], array_slice($progress, -5));
        self::assertCount(500, $this->stored['genre']);
    }

    public function testARunStartsMeasuringUnlessMeasuringAskedForIt(): void
    {
        $this->generate(new ComparedSongsInMemory(), 'full');
        self::assertEquals([new MeasureSongSoundsMessage(automatic: false)], $this->rounds);

        $this->handler(new ComparedSongsInMemory(), [])(new GenerateRecommendationsCommand('incremental', foreground: true, startsMeasuring: false));
        self::assertCount(1, $this->rounds);
    }

    /** @param array<string, array<string, int>> $histories */
    private function generate(ComparedSongsInterface $songs, string $mode, array $histories = []): RecommendationGenerationResult
    {
        $result = $this->handler($songs, $histories)(new GenerateRecommendationsCommand($mode, foreground: true));
        self::assertInstanceOf(RecommendationGenerationResult::class, $result);

        return $result;
    }

    private function job(RecommendationGenerationResult $result): RecommendationJob
    {
        return $this->jobs->getById(Uuid::fromString($result->jobId)) ?? self::fail('The run has a job.');
    }

    /** @param array<string, array<string, int>> $histories */
    private function handler(ComparedSongsInterface $songs, array $histories): GenerateRecommendationsHandler
    {
        $activity = $this->createStub(ActivityPortInterface::class);
        $activity->method('getAllListeningHistories')->willReturn($histories);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            if ($message instanceof DeleteGeneratedRecommendationsBySourceCommand) {
                foreach ($message->sharedNames as $name) {
                    unset($this->stored[$name][$message->sourceId]);
                }
            } elseif ($message instanceof DeleteGeneratedRecommendationsOfSongsCommand) {
                $gone = array_flip($message->songs);
                $this->stored = array_map(static fn (array $sources): array => array_map(
                    static fn (array $targets): array => array_diff_key($targets, $gone),
                    array_diff_key($sources, $gone),
                ), $this->stored);
            } elseif ($message instanceof SaveRecommendationCommand) {
                $this->stored[$message->getName()][$message->getSourceId()][$message->getTargetId()] = $message->getScore();
            } elseif ($message instanceof MeasureSongSoundsMessage) {
                $this->rounds[] = $message;
            }

            return new Envelope($message, [new HandledStamp(true, 'store')]);
        });

        return new GenerateRecommendationsHandler(
            $bus,
            $songs,
            $activity,
            new CollaborativeFilteringCalculator(),
            $this->jobs,
            $this->createStub(SystemSettingsPortInterface::class),
            new NullLogger(),
        );
    }

    /** @return array{album: string, sound: list<float>} */
    private static function sound(string $album, float $position): array
    {
        return ['album' => $album, 'sound' => [$position, ...array_fill(0, SoundMeasure::COUNT - 1, 0.0)]];
    }
}
