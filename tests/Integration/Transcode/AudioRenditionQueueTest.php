<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Integration\MediaRuntimePersistenceHarness;
use App\Transcode\Application\DTO\AudioRenditionClaim;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\DTO\AudioRenditionRuntimeSnapshot;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Infrastructure\Doctrine\AudioRenditionRuntime;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** The queue of audio renditions on migrated PostgreSQL, with the web server and the worker on connections of their own. */
final class AudioRenditionQueueTest extends TestCase
{
    use MediaRuntimePersistenceHarness {
        setUp as private prepareDatabase;
    }

    private AudioRenditionRuntime $web;
    private AudioRenditionRuntime $media;

    protected function setUp(): void
    {
        $this->prepareDatabase();
        $this->web = new AudioRenditionRuntime($this->first);
        $this->media = new AudioRenditionRuntime($this->second);
    }

    public function testWhatSomebodyWaitsForGoesFirstInItsOrderAndWhatWasLeftLastTheLatestFirst(): void
    {
        foreach (['left long ago' => 300, 'song' => 0, 'left lately' => 60, 'part' => 20] as $track => $askedSecondsAgo) {
            $this->web->admit(self::song($track));
            $this->askedAgo($track, $askedSecondsAgo);
        }
        self::assertSame(['song', 'part', 'left lately', 'left long ago'], $this->waiting());

        $this->web->watch(self::song('left long ago')->key());

        self::assertSame(['left long ago', 'song', 'part', 'left lately'], $this->waiting(), 'Its listener is back, and it was queued first.');
    }

    public function testAskingAgainKeepsWorkInTheQueueAndWatchingFinishedWorkChangesNothing(): void
    {
        $this->web->admit(self::song('song'));
        $this->askedAgo('song', 60);
        self::assertTrue($this->web->enqueue(self::song('song')));
        self::assertLessThan(5, $this->secondsSinceAsked('song'));

        $this->finish($this->claim(self::song('song')));
        $this->askedAgo('song', 60);

        self::assertSame('complete', $this->web->watch(self::song('song')->key())?->state);
        self::assertGreaterThan(50, $this->secondsSinceAsked('song'));
        self::assertNull($this->web->watch(self::song('another')->key()));
    }

    public function testQueuedWorkThatNobodyAskedForWithinAnHourIsForgotten(): void
    {
        foreach (['left' => 61, 'asked for' => 59, 'claimed' => 61, 'its worker died' => 61, 'complete' => 61, 'failed' => 61] as $track => $minutesAgo) {
            $this->web->admit(self::song($track));
            if (!in_array($track, ['left', 'asked for'], true)) {
                $claims[$track] = $this->claim(self::song($track));
            }
            $this->askedAgo($track, $minutesAgo * 60);
        }
        $this->finish($claims['complete']);
        self::assertTrue($this->media->fail($claims['failed'], 'invalid input'));
        $this->first->executeStatement("UPDATE audio_rendition_runtime SET lease_expires_at = clock_timestamp() - interval '1 second' WHERE track_key = 'its worker died'");

        $this->media->removeAbandoned();

        self::assertSame(['asked for', 'claimed', 'complete', 'failed'], $this->first->fetchFirstColumn('SELECT track_key FROM audio_rendition_runtime ORDER BY track_key'));
    }

    public function testAMemberHasTwoUnfinishedConversionsAtMost(): void
    {
        self::assertTrue($this->web->enqueue(self::part(1), $this->userId));
        self::assertTrue($this->web->enqueue(self::part(2), $this->userId));

        self::assertFalse($this->web->enqueue(self::part(3), $this->userId));
        self::assertTrue($this->web->enqueue(self::part(2), $this->userId), 'Asking again for one of them is no third.');
        self::assertTrue($this->web->enqueue(self::copy(), null), 'A copy takes seconds and counts for nobody.');
        self::assertTrue($this->web->enqueue(self::part(4), $this->anotherMember()));
        self::assertTrue($this->web->enqueue(self::part(4), $this->userId), 'One that another member waits for is joined.');

        $this->finish($this->claim(self::part(1)));

        self::assertTrue($this->web->enqueue(self::part(3), $this->userId));
        self::assertSame(['part 2', 'part 3'], $this->conversionsOf($this->userId));
    }

    public function testAQueuedConversionThatItsMemberLeftMakesWayForAnother(): void
    {
        $this->web->enqueue(self::part(1), $this->userId);
        $this->web->enqueue(self::part(2), $this->userId);
        $this->askedAgo('part 1', 60);

        self::assertTrue($this->web->enqueue(self::part(3), $this->userId));

        self::assertSame(['part 2', 'part 3'], $this->conversionsOf($this->userId));
        $this->claim(self::part(2));
        $this->askedAgo('part 2', 60);
        self::assertFalse($this->web->enqueue(self::part(4), $this->userId), 'One that runs keeps its place.');
    }

    /** Requests of one member take turns, so that both of them cannot see the last place free. */
    public function testTwoRequestsCannotTakeTheLastPlaceTogether(): void
    {
        $this->web->enqueue(self::part(1), $this->userId);
        $this->first->beginTransaction();
        self::assertTrue($this->web->enqueue(self::part(2), $this->userId));
        $this->second->executeStatement("SET lock_timeout = '100ms'");
        try {
            new AudioRenditionRuntime($this->second)->enqueue(self::part(3), $this->userId);
            self::fail('It must wait for the other request.');
        } catch (DriverException $error) {
            self::assertSame('55P03', $error->getSQLState());
        }
        $this->first->commit();

        self::assertFalse(new AudioRenditionRuntime($this->second)->enqueue(self::part(3), $this->userId));
    }

    #[TestWith(['complete'])]
    #[TestWith(['fail'])]
    #[TestWith(['refuse'])]
    public function testTheEndOfAConversionForgetsWhoseItWas(string $end): void
    {
        $this->web->enqueue(self::part(1), $this->userId);
        $claim = $this->claim(self::part(1));
        self::assertSame(['part 1'], $this->conversionsOf($this->userId));
        self::assertSame(3_600_000, $claim->runtime->input->lengthMs);

        $end === 'complete' ? $this->finish($claim) : self::assertTrue($this->media->{$end}($claim, 'invalid input'));

        self::assertSame([], $this->conversionsOf($this->userId));
    }

    public function testWorkThatEndedIsQueuedAgainOnlyInTheAttemptThatTheRequestSaw(): void
    {
        $this->web->enqueue(self::part(1), $this->userId);
        $claim = $this->claim(self::part(1));
        $this->finish($claim);

        // A request that saw it running, and one that saw an earlier attempt.
        self::assertTrue($this->web->enqueue(self::part(1), $this->userId));
        self::assertTrue($this->web->enqueue(self::part(1), $this->userId, $claim->runtime->generation - 1));
        self::assertSame('complete', $this->web->find(self::part(1)->key())?->state);

        self::assertTrue($this->web->enqueue(self::part(1), $this->userId, $claim->runtime->generation));

        $queued = $this->web->find(self::part(1)->key());
        self::assertSame(['pending', $claim->runtime->generation, null, false], [$queued?->state, $queued?->generation, $queued?->finalPath, $queued?->ownershipLive]);
        self::assertSame(['part 1'], $this->conversionsOf($this->userId));
        self::assertNotNull($this->media->claim(self::part(1)->key(), $this->worker('b')));
    }

    public function testAFailureIsRecentForAMinute(): void
    {
        $this->web->admit(self::song('song'));
        self::assertTrue($this->media->refuse($this->claim(self::song('song')), 'No space left on device'));
        self::assertTrue($this->web->find(self::song('song')->key())?->failedLately);

        $this->first->executeStatement("UPDATE audio_rendition_runtime SET updated_at = clock_timestamp() - interval '61 seconds'");

        self::assertFalse($this->web->find(self::song('song')->key())->failedLately);
    }

    public function testTheQueueIsReadThroughTheIndexOfUnfinishedWork(): void
    {
        $this->first->executeStatement(<<<'SQL'
            INSERT INTO audio_rendition_runtime (rendition_key, track_key, source_signature, source_path, format, bitrate, output_directory, state, generation, updated_at, requested_at)
            SELECT md5(n::text), 'track ' || n, 'a.opus', '/media/a.flac', 'opus', 128000, '/media/derived', 'complete', 1, clock_timestamp(), clock_timestamp() FROM generate_series(1, 5000) n
            SQL);
        $this->first->executeStatement('ANALYZE audio_rendition_runtime');
        $claimable = "state IN ('pending', 'running') AND (claim_token IS NULL OR lease_expires_at <= clock_timestamp())";

        $plan = implode("\n", $this->first->fetchFirstColumn("EXPLAIN SELECT * FROM audio_rendition_runtime WHERE {$claimable} ORDER BY requested_at DESC LIMIT 100"));

        self::assertStringContainsString('idx_audio_rendition_runtime_pending', $plan);
    }

    private static function song(string $track): AudioRenditionInput
    {
        return new AudioRenditionInput($track, 'song.opus', '/media/song.flac', AudioRenditionFormat::Opus, 128_000, '/media/derived/' . $track);
    }

    private static function part(int $number): AudioRenditionInput
    {
        return new AudioRenditionInput('part ' . $number, 'part.opus', '/media/part.wma', AudioRenditionFormat::Opus, 128_000, '/media/derived/part ' . $number, lengthMs: 3_600_000);
    }

    private static function copy(): AudioRenditionInput
    {
        return new AudioRenditionInput('copy', 'copy.m4a', '/media/part.mp3', AudioRenditionFormat::Mp3, null, '/media/derived/copy', 'copy', 0, 'mp4', '0123456789abcdef');
    }

    private function claim(AudioRenditionInput $input): AudioRenditionClaim
    {
        $claim = $this->media->claim($input->key(), $this->worker());
        self::assertNotNull($claim);

        return $claim;
    }

    private function finish(AudioRenditionClaim $claim): void
    {
        $final = $claim->runtime->generationDirectory() . '/' . $claim->runtime->input->sourceSignature;
        self::assertTrue($this->media->start($claim, $final . '.part', $final));
        self::assertTrue($this->media->complete($claim));
    }

    private function askedAgo(string $track, int $seconds): void
    {
        $this->first->executeStatement("UPDATE audio_rendition_runtime SET requested_at = clock_timestamp() - ? * interval '1 second' WHERE track_key = ?", [$seconds, $track]);
    }

    private function secondsSinceAsked(string $track): float
    {
        return (float) $this->first->fetchOne('SELECT EXTRACT(epoch FROM clock_timestamp() - requested_at) FROM audio_rendition_runtime WHERE track_key = ?', [$track]);
    }

    /** @return list<string> */
    private function waiting(): array
    {
        return array_map(static fn (AudioRenditionRuntimeSnapshot $row): string => $row->input->trackKey, $this->media->pending());
    }

    /** @return list<string> */
    private function conversionsOf(Uuid $member): array
    {
        return $this->first->fetchFirstColumn('SELECT track_key FROM audio_rendition_runtime WHERE requester_user_id = ? ORDER BY track_key', [$member->toString()]);
    }

    private function anotherMember(): Uuid
    {
        $id = new Uuid();
        $this->first->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Another listener', 'listener@baander.app', 'hash', clock_timestamp(), clock_timestamp())",
            [$id->toString(), new PublicId()->toString()],
        );

        return $id;
    }
}
