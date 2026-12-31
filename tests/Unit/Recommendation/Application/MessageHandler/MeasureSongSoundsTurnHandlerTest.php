<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recommendation\Application\MessageHandler;

use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Recommendation\Application\Command\GenerateRecommendationsCommand;
use App\Recommendation\Application\DTO\SongToMeasure;
use App\Recommendation\Application\Message\MeasureSongSoundsMessage;
use App\Recommendation\Application\MessageHandler\MeasureSongSoundsTurnHandler;
use App\Recommendation\Application\Port\SongSoundStoreInterface;
use App\Recommendation\Application\Service\SongSoundMeter;
use App\Recommendation\Domain\Sound\SoundMeasure;
use App\Shared\Application\Actor;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Service\WorkRounds;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\Sound\SoundPicture;
use App\Transcode\Application\Port\Sound\SoundPictureException;
use App\Transcode\Application\Port\Sound\SoundPicturePort;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class MeasureSongSoundsTurnHandlerTest extends TestCase
{
    /** @var array<string, list<float>|null> what was kept, by song */
    private array $kept = [];

    /** @var list<string> the songs that wait a day */
    private array $putOff = [];

    /** @var list<object> */
    private array $sent = [];

    /** @var array<string, SoundPictureException|\InvalidArgumentException> what goes wrong with a song's file */
    private array $faults = [];

    /** @var list<string> the songs whose file was drawn, by path */
    private array $drawn = [];

    private bool $automaticOn = true;
    private int $secondsPerSong = 1;
    private ?string $cancelledAt = null;
    private WorkRounds $rounds;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->rounds = new WorkRounds(new ArrayAdapter());
        $this->clock = new MockClock();
    }

    public function testARoundMeasuresTheWaitingSongsAndAsksForTheirRecommendations(): void
    {
        $this->handler(['a', 'b'])(new MeasureSongSoundsMessage(automatic: true));

        self::assertSame(['a', 'b'], array_keys($this->kept));
        self::assertCount(SoundMeasure::COUNT, $this->kept['a'] ?? []);
        self::assertEquals([new GenerateRecommendationsCommand('incremental', automatic: true, actor: Actor::SYSTEM, startsMeasuring: false)], $this->sent);
        self::assertNotNull($this->rounds->start(MeasureSongSoundsTurnHandler::WORK));
    }

    public function testARoundThatAnAdministratorStartedGoesOnWhileAutomaticRecommendationsAreOff(): void
    {
        $this->automaticOn = false;

        $this->handler(['a'])(new MeasureSongSoundsMessage(automatic: true));
        self::assertSame([], $this->kept);
        self::assertSame([], $this->sent);

        $this->handler(['a'])(new MeasureSongSoundsMessage(automatic: false));
        self::assertSame(['a'], array_keys($this->kept));
        self::assertEquals([new GenerateRecommendationsCommand('incremental', automatic: false, actor: Actor::SYSTEM, startsMeasuring: false)], $this->sent);
    }

    public function testATurnEndsAfterAWhileAndTheNextGoesOnBehindIt(): void
    {
        $this->secondsPerSong = 7;
        $songs = array_map(static fn (int $number): string => sprintf('song %02d', $number), range(1, 25));
        $handler = $this->handler($songs);

        $handler(new MeasureSongSoundsMessage(automatic: true));
        self::assertCount(3, $this->kept);
        $next = array_pop($this->sent);
        self::assertInstanceOf(MeasureSongSoundsMessage::class, $next);
        self::assertSame(['song 03', 3, true], [$next->after, $next->measured, $next->automatic]);

        while ($next instanceof MeasureSongSoundsMessage) {
            $handler($next);
            $next = array_pop($this->sent);
        }
        self::assertSame($songs, array_keys($this->kept));
        self::assertInstanceOf(GenerateRecommendationsCommand::class, $next);
        self::assertSame([], $this->sent);
    }

    public function testARoundThatMeasuredNothingAsksForNothing(): void
    {
        $this->faults = ['away' => new \InvalidArgumentException('Media source file not found.'), 'broken' => new SoundPictureException('Invalid data found', true)];

        $this->handler(['away', 'broken'])(new MeasureSongSoundsMessage(automatic: true));

        // The broken file is not tried again; the one that is away is.
        self::assertSame(['broken' => null], $this->kept);
        self::assertSame([], $this->sent);
    }

    public function testOneFailureIsPassedOverAndManyInARowEndTheRound(): void
    {
        $songs = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i'];
        $this->faults = array_fill_keys(['b', 'd', 'e', 'f', 'g', 'h'], new SoundPictureException('The execution daemon is gone.', false));

        $this->handler($songs)(new MeasureSongSoundsMessage(automatic: true));

        self::assertSame(['a', 'c'], array_keys($this->kept));
        self::assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'], $this->drawn);
        self::assertCount(1, $this->sent);
        self::assertInstanceOf(GenerateRecommendationsCommand::class, $this->sent[0]);

        // The songs that failed do not hold up the ones behind them.
        $this->handler($songs)(new MeasureSongSoundsMessage(automatic: true));
        self::assertSame(['a', 'c', 'i'], array_keys($this->kept));
        self::assertSame(['b', 'd', 'e', 'f', 'g', 'h'], $this->putOff);
    }

    public function testFailuresThatTakeAWholeTurnEachEndTheRoundToo(): void
    {
        $songs = ['a', 'b', 'c', 'd', 'e', 'f', 'g'];
        $this->faults = array_fill_keys($songs, new SoundPictureException('Native execution deadline exceeded.', false));
        $this->secondsPerSong = 60;
        $handler = $this->handler($songs);

        $handler(new MeasureSongSoundsMessage(automatic: true));
        while (($next = array_pop($this->sent)) instanceof MeasureSongSoundsMessage) {
            $handler($next);
        }

        self::assertSame(['a', 'b', 'c', 'd', 'e'], $this->drawn);
        self::assertNull($next);
    }

    public function testASecondRoundDoesNotRunBesideTheFirst(): void
    {
        $first = $this->rounds->start(MeasureSongSoundsTurnHandler::WORK);

        $this->handler(['a'])(new MeasureSongSoundsMessage(automatic: true));
        self::assertSame([], $this->drawn);

        $this->handler(['a'])(new MeasureSongSoundsMessage(automatic: true, round: $first));
        self::assertSame(['a'], $this->drawn);
    }

    public function testATurnOfAReplacedRoundMeasuresNothing(): void
    {
        $this->rounds->start(MeasureSongSoundsTurnHandler::WORK);

        $this->handler(['a'])(new MeasureSongSoundsMessage(automatic: true, round: Uuid::v7()->toString(), after: 'x'));

        self::assertSame([], $this->drawn);
        self::assertSame([], $this->sent);
    }

    public function testACancelledTurnEndsTheRound(): void
    {
        $this->cancelledAt = 'a';

        try {
            $this->handler(['a', 'b'])(new MeasureSongSoundsMessage(automatic: true));
            self::fail('The cancellation reaches the worker.');
        } catch (JobCancelledException) {
            self::assertSame(['a'], $this->drawn);
        }

        self::assertSame([], $this->sent);
        self::assertNotNull($this->rounds->start(MeasureSongSoundsTurnHandler::WORK));
    }

    /** @param list<string> $songs in the order of their IDs */
    private function handler(array $songs): MeasureSongSoundsTurnHandler
    {
        $store = $this->createStub(SongSoundStoreInterface::class);
        $store->method('waiting')->willReturnCallback(fn (int $version, ?string $after, int $limit): array => array_filter(
            $songs,
            fn (string $song): bool => ($after === null || $song > $after) && !array_key_exists($song, $this->kept) && !in_array($song, $this->putOff, true),
        ) |> (static fn (array $waiting): array => array_slice($waiting, 0, $limit))
            |> (static fn (array $page): array => array_map(static fn (string $song): SongToMeasure => new SongToMeasure($song, new Uuid()->toString(), $song, 0, 200.0, 'hash'), $page)));
        $store->method('keep')->willReturnCallback(function (SongToMeasure $song, int $version, ?array $sound): void {
            self::assertSame(SoundMeasure::VERSION, $version);
            $this->kept[$song->id] = $sound;
        });
        $store->method('putOff')->willReturnCallback(function (SongToMeasure $song): void {
            $this->putOff[] = $song->id;
        });

        $files = $this->createStub(LibraryMediaFileResolverInterface::class);
        $files->method('resolve')->willReturnCallback(fn (Uuid $library, string $path): string => ($this->faults[$path] ?? null) instanceof \InvalidArgumentException ? throw $this->faults[$path] : $path);
        $painter = $this->createStub(SoundPicturePort::class);
        $painter->method('draw')->willReturnCallback(function (string $path): SoundPicture {
            $this->drawn[] = $path;
            $this->clock->sleep($this->secondsPerSong);

            return isset($this->faults[$path]) ? throw $this->faults[$path] : new SoundPicture(str_repeat("\x40", SoundPicture::BANDS * SoundPicture::COLUMNS_PER_PART));
        });

        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturnCallback(fn (): bool => $this->automaticOn);
        $cancellation = $this->createStub(JobCancellationCheckpointInterface::class);
        $cancellation->method('check')->willReturnCallback(function (): void {
            if ($this->cancelledAt !== null && in_array($this->cancelledAt, $this->drawn, true)) {
                throw new JobCancelledException('job');
            }
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->sent[] = $message;

            return new Envelope($message);
        });

        return new MeasureSongSoundsTurnHandler($store, new SongSoundMeter($files, $painter, $store), $this->rounds, $settings, $cancellation, $bus, $this->clock, new NullLogger());
    }
}
