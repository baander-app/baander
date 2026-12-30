<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\CoroutineCanceledException;
use App\Tests\Fixtures\Transcode\PooledConnection;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\DTO\AudioRenditionRuntimeSnapshot;
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Exception\AudioRenditionFailedException;
use App\Transcode\Application\Exception\MediaEncodingProhibitedException;
use App\Transcode\Application\Port\AudioRendition;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Infrastructure\Doctrine\PooledDatabase;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
use App\Transcode\Infrastructure\Transcode\AudioRenditionCache;
use Doctrine\Common\EventManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Swoole\Coroutine;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;

final class AudioRenditionCacheTest extends TestCase
{
    private string $root;
    private string $source;
    private AudioRenditionRuntimePort&Stub $runtime;
    private AudioRenditionInput $input;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/audio-cache-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        $this->source = $this->root . '/source.flac';
        file_put_contents($this->source, 'source');
        $this->runtime = $this->createStub(AudioRenditionRuntimePort::class);
        $this->runtime->method('admit')->willReturnCallback(function (AudioRenditionInput $input): AudioRenditionRuntimeSnapshot {
            $this->input = $input;
            return $this->snapshot('pending');
        });
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testCompletedWorkerOutputIsReturnedAsARangeCapableFile(): void
    {
        $this->runtime->method('find')->willReturnCallback(function (): AudioRenditionRuntimeSnapshot {
            $this->write('finished');
            return $this->snapshot('complete');
        });
        $rendition = $this->cache()->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertTrue($rendition->isComplete());
        self::assertSame('finished', file_get_contents($rendition->path));
    }

    public function testCopyUsesSelectedStreamWithoutBitrateAndReturnsCompletedMp4(): void
    {
        $this->runtime->method('find')->willReturnCallback(function (): AudioRenditionRuntimeSnapshot {
            $this->write('copied');
            return $this->snapshot('complete');
        });
        $rendition = $this->cache()->openCopy('track', $this->source, hash_file('xxh3', $this->source), 3);
        self::assertSame('copy', $this->input->mode);
        self::assertNull($this->input->bitrate);
        self::assertSame(3, $this->input->streamIndex);
        self::assertSame('mp4', $this->input->outputContainer);
        self::assertSame('audio/mp4', $rendition->mimeType());
        self::assertTrue($rendition->isComplete());
    }

    public function testCopyNeverExposesIncompleteMp4BytesAndAsksToComeBack(): void
    {
        $this->runtime->method('find')->willReturnCallback(function (): AudioRenditionRuntimeSnapshot {
            $this->write('incomplete', true);
            return $this->snapshot('running');
        });
        $this->expectExceptionObject(new AudioRenditionBusyException('The stream copy still runs after the whole start wait.'));
        $this->cache()->openCopy('track', $this->source, hash_file('xxh3', $this->source), 0);
    }

    public function testACopyOfMp3AudioIsAnotherPresentationThanOneOfAac(): void
    {
        $this->runtime->method('find')->willReturnCallback(function (): AudioRenditionRuntimeSnapshot {
            $this->write('copied');
            return $this->snapshot('complete');
        });
        $hash = (string) hash_file('xxh3', $this->source);
        $this->cache()->openCopy('track', $this->source, $hash, 0);
        $aac = $this->input;

        $copy = $this->cache()->openCopy('track', $this->source, $hash, 0, AudioRenditionFormat::Mp3);

        self::assertSame(['copy', AudioRenditionFormat::Mp3, 'mp4', null], [$this->input->mode, $this->input->format, $this->input->outputContainer, $this->input->bitrate]);
        self::assertNotSame($aac->key(), $this->input->key());
        self::assertNotSame($aac->sourceSignature, $this->input->sourceSignature);
        self::assertSame('audio/mp4', $copy->mimeType());
    }

    public function testPreparingAnEncodeQueuesItForTheMemberAndDoesNotWait(): void
    {
        $member = new Uuid();
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('find')->willReturnCallback(fn (): ?AudioRenditionRuntimeSnapshot => isset($this->input) ? $this->snapshot('running') : null);
        $runtime->expects(self::exactly(2))->method('enqueue')->willReturnCallback(function (AudioRenditionInput $input, ?Uuid $requester, ?int $ended) use ($member): bool {
            self::assertSame([$member, null], [$requester, $ended]);
            $this->input = $input;
            return true;
        });
        $runtime->expects(self::never())->method('admit');
        $cache = $this->cache(startTimeoutSeconds: 5, runtime: $runtime);

        $start = microtime(true);
        self::assertNull($cache->prepare($member, 'part', $this->source, AudioRenditionFormat::Opus, 128_000, 3_600_000));
        self::assertNull($cache->prepare($member, 'part', $this->source, AudioRenditionFormat::Opus, 128_000, 3_600_000));

        self::assertLessThan(1, microtime(true) - $start);
        self::assertSame(['encode', AudioRenditionFormat::Opus, 128_000, 3_600_000], [$this->input->mode, $this->input->format, $this->input->bitrate, $this->input->lengthMs]);
    }

    public function testPreparingACopyQueuesItForNobodyAndReturnsItOnceItIsComplete(): void
    {
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('find')->willReturnCallback(fn (): ?AudioRenditionRuntimeSnapshot => isset($this->input) ? $this->snapshot('complete') : null);
        $runtime->expects(self::once())->method('enqueue')->with(self::anything(), null, null)->willReturnCallback(function (AudioRenditionInput $input): bool {
            $this->input = $input;
            return true;
        });
        $cache = $this->cache(runtime: $runtime);
        $prepare = fn (): ?AudioRendition => $cache->prepareCopy('part', $this->source, (string) hash_file('xxh3', $this->source), 0, AudioRenditionFormat::Mp3);

        self::assertNull($prepare());
        $this->write('copied');

        self::assertSame(['copied', 'audio/mp4'], [file_get_contents((string) $prepare()?->path), $prepare()?->mimeType()]);
        self::assertSame(['copy', AudioRenditionFormat::Mp3], [$this->input->mode, $this->input->format]);
    }

    public function testPreparingACompleteEncodeReturnsItWithoutAskingAgain(): void
    {
        $runtime = $this->endedRuntime(static fn (self $test): AudioRenditionRuntimeSnapshot => $test->snapshot('complete', 3));
        $runtime->expects(self::never())->method('enqueue');
        $cache = $this->cache(runtime: $runtime);
        $this->write('encoded', generation: 3);

        self::assertSame('encoded', file_get_contents((string) $this->prepared($cache)?->path));
    }

    /** @param \Closure(self): AudioRenditionRuntimeSnapshot $ended */
    #[DataProvider('endsThatArePreparedAgain')]
    public function testPreparingWorkThatHasEndedWithoutAFileQueuesThatAttemptAgain(\Closure $ended): void
    {
        $runtime = $this->endedRuntime($ended);
        $runtime->expects(self::once())->method('enqueue')->with(self::anything(), self::isInstanceOf(Uuid::class), 3)->willReturn(true);

        self::assertNull($this->prepared($this->cache(aacImplementation: 'ffmpeg', runtime: $runtime)));
    }

    /** @return iterable<string, array{\Closure(self): AudioRenditionRuntimeSnapshot}> */
    public static function endsThatArePreparedAgain(): iterable
    {
        yield 'complete, and its file left the cache' => [static fn (self $test): AudioRenditionRuntimeSnapshot => $test->snapshot('complete', 3)];
        yield 'a failure that has nothing to do with the file, some time ago' => [static fn (self $test): AudioRenditionRuntimeSnapshot => $test->refusal(3)];
        yield 'a failure of another AAC implementation' => [static fn (self $test): AudioRenditionRuntimeSnapshot => new AudioRenditionRuntimeSnapshot(
            $test->input->key(), $test->input, 'failed', 3, null, null, 'missing', failedAacImplementation: AacImplementation::Bac)];
    }

    /** @param \Closure(self): AudioRenditionRuntimeSnapshot $failed */
    #[DataProvider('failuresToAnswer')]
    public function testPreparingWorkThatFailedSaysSo(\Closure $failed): void
    {
        $runtime = $this->endedRuntime($failed);
        $runtime->expects(self::never())->method('enqueue');

        $this->expectException(AudioRenditionFailedException::class);
        $this->expectExceptionMessage('invalid input');
        $this->prepared($this->cache(runtime: $runtime));
    }

    /** @return iterable<string, array{\Closure(self): AudioRenditionRuntimeSnapshot}> */
    public static function failuresToAnswer(): iterable
    {
        yield 'for good' => [static fn (self $test): AudioRenditionRuntimeSnapshot => new AudioRenditionRuntimeSnapshot(
            $test->input->key(), $test->input, 'failed', 3, null, null, 'invalid input')];
        yield 'for a reason that may pass, a moment ago' => [static fn (self $test): AudioRenditionRuntimeSnapshot => new AudioRenditionRuntimeSnapshot(
            $test->input->key(), $test->input, 'failed', 3, null, null, 'invalid input', failureRetryable: true, failedLately: true)];
    }

    public function testAMemberWithTooManyUnfinishedConversionsIsToldToComeBack(): void
    {
        $runtime = $this->createStub(AudioRenditionRuntimePort::class);
        $runtime->method('enqueue')->willReturn(false);

        $this->expectException(AudioRenditionBusyException::class);
        $this->prepared($this->cache(runtime: $runtime));
    }

    public function testNobodyPreparedMeansNothingToOpenAndNoWork(): void
    {
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('find')->willReturn(null);
        $runtime->expects(self::never())->method('admit');
        $runtime->expects(self::never())->method('enqueue');
        $cache = $this->cache(startTimeoutSeconds: 5, runtime: $runtime);

        self::assertNull($cache->openPrepared('part', $this->source, AudioRenditionFormat::Opus, 128_000));
        self::assertNull($cache->openPreparedCopy('part', $this->source, (string) hash_file('xxh3', $this->source), 0));
    }

    public function testPreparedWorkIsWaitedForAndNeverRepeated(): void
    {
        $states = ['pending', 'running', 'complete'];
        $runtime = $this->endedRuntime(function (self $test) use (&$states): AudioRenditionRuntimeSnapshot {
            $state = array_shift($states) ?? 'complete';
            if ($state === 'running') {
                $test->write('first bytes', true);
            }
            return $test->snapshot($state);
        });
        $runtime->expects(self::never())->method('admit');
        $runtime->expects(self::never())->method('resetCompleted');
        $cache = $this->cache(startTimeoutSeconds: 5, runtime: $runtime);
        $open = fn (): ?AudioRendition => $cache->openPrepared('part', $this->source, AudioRenditionFormat::Opus, 128_000);

        self::assertFalse($open()?->isComplete());
        self::assertNull($open(), 'Complete, and its file left the cache.');
    }

    public function testAFailureOfPreparedWorkIsNotRepeatedByTheRequestForItsBytes(): void
    {
        $runtime = $this->endedRuntime(static fn (self $test): AudioRenditionRuntimeSnapshot => new AudioRenditionRuntimeSnapshot(
            $test->input->key(), $test->input, 'failed', 3, null, null, 'missing', failedAacImplementation: AacImplementation::Bac));
        $runtime->expects(self::never())->method('resetFailed');

        $this->expectException(AudioRenditionFailedException::class);
        $this->cache(aacImplementation: 'ffmpeg', runtime: $runtime)->openPrepared('part', $this->source, AudioRenditionFormat::Opus, 128_000);
    }

    public function testAWaitingRequestLooksAtTheRowSeldomAndReturnsTheConnectionAfterEachLook(): void
    {
        $looks = 0;
        $connection = new PooledConnection();
        $this->runtime->method('find')->willReturnCallback(function () use (&$looks): AudioRenditionRuntimeSnapshot {
            ++$looks;
            return $this->snapshot('pending', live: false);
        });
        try {
            $this->cache(.3, lookSeconds: .2, connection: $connection)->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
            self::fail('No slot took the work.');
        } catch (AudioRenditionBusyException) {
            self::assertSame(3, $looks, 'At the beginning, after 0.2 seconds and at the end.');
            self::assertSame(2, $connection->releases);
        }
    }

    #[DataProvider('copyAndEncodeStarts')]
    public function testOutputBringsTheNextLookForwardWhileTheRowIsStillThatOfAQueuedAttempt(bool $copy): void
    {
        $looks = 0;
        $this->runtime->method('find')->willReturnCallback(function () use (&$looks, $copy): AudioRenditionRuntimeSnapshot {
            if (++$looks > 1) {
                return $this->snapshot($copy ? 'complete' : 'running', 2);
            }
            // A worker claims the next generation as soon as this look is over.
            $this->write('audio', !$copy, 2);
            return $this->snapshot('pending', live: false);
        });
        $cache = $this->cache(20, lookSeconds: 10);
        $start = microtime(true);

        $rendition = $copy
            ? $cache->openCopy('track', $this->source, (string) hash_file('xxh3', $this->source), 0)
            : $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);

        self::assertSame($copy, $rendition->isComplete());
        self::assertLessThan(5, microtime(true) - $start);
        self::assertSame(2, $looks);
    }

    public function testAReaderOfARunningEncodeLooksAtTheRowSeldomAndEndsAsSoonAsItIsPublished(): void
    {
        $looks = 0;
        $connection = new PooledConnection();
        $this->runtime->method('find')->willReturnCallback(function () use (&$looks): AudioRenditionRuntimeSnapshot {
            ++$looks;
            if (!is_file($this->path())) {
                $this->write(str_repeat('x', 1_048_576), true);
            }
            return $this->snapshot(is_file($this->path()) ? 'complete' : 'running');
        });
        $rendition = $this->cache(5, lookSeconds: 60, connection: $connection)->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        $looks = $connection->releases = 0;

        $bytes = 0;
        foreach ($rendition->chunks() as $chunk) {
            $bytes += strlen($chunk);
            if ($bytes === 1_048_576) {
                rename($this->path() . '.part', $this->path());
            }
        }

        self::assertSame(1_048_576, $bytes);
        self::assertSame([2, 2], [$looks, $connection->releases], 'One look at the beginning, and one when the file has its final name.');
    }

    public function testEachUseOfAFinishedFileIsRecordedToTheHourWithoutChangingTheFilesDate(): void
    {
        $this->runtime->method('find')->willReturnCallback(fn (): AudioRenditionRuntimeSnapshot => $this->snapshot('complete'));
        $cache = $this->cache();
        $format = AudioRenditionFormat::Mp3;
        $signature = $format->sourceSignature($this->source, 192000, (int) filemtime($this->source), (int) filesize($this->source));
        $this->input = new AudioRenditionInput('track', $signature, $this->source, $format, 192000, $this->root . '/audio-renditions/track/' . $signature);
        $this->write('finished');
        [$made, $used] = [time() - 10 * 86400, time() - 2 * 86400];
        touch($this->path(), $made, $used);

        $path = (string) $cache->findComplete('track', $this->source, $format, 192000)?->path;

        clearstatcache();
        self::assertSame($made, filemtime($path), 'A player that asks for its next bytes compares this date.');
        self::assertEqualsWithDelta(time(), fileatime($path), 5);

        touch($path, $made, $recently = time() - 1800);
        $cache->findComplete('track', $this->source, $format, 192000);
        clearstatcache();
        self::assertSame($recently, fileatime($path));
    }

    public function testGrowingReaderRetainsItsOpenFileAcrossFinalRename(): void
    {
        $this->runtime->method('find')->willReturnCallback(function (): AudioRenditionRuntimeSnapshot {
            if (!isset($this->input)) {
                throw new \LogicException('Not admitted.');
            }
            if (!is_file($this->path()) && !is_file($this->path() . '.part')) {
                $this->write('first-', true);
            }
            return $this->snapshot(is_file($this->path()) ? 'complete' : 'running');
        });
        $rendition = $this->cache()->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertFalse($rendition->isComplete());
        $chunks = $rendition->chunks();
        self::assertInstanceOf(\Generator::class, $chunks);
        self::assertSame('first-', $chunks->current());
        file_put_contents($this->path() . '.part', 'second', FILE_APPEND);
        rename($this->path() . '.part', $this->path());
        $chunks->next();
        self::assertSame('second', $chunks->current());
        $chunks->next();
        self::assertFalse($chunks->valid());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCancelledConsumerStopsBeforeAnotherRuntimeLookupOrBufferedChunk(): void
    {
        $lookups = 0;
        $this->runtime->method('find')->willReturnCallback(function () use (&$lookups): AudioRenditionRuntimeSnapshot {
            ++$lookups;
            if (!is_file($this->path().'.part')) {
                $this->write(str_repeat('x', 131_072), true);
            }
            return $this->snapshot('running');
        });
        $rendition = $this->cache()->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        $observed = [];
        $partialPath = $this->path().'.part';
        $hasOpenPartial = static function () use ($partialPath): bool {
            foreach (get_resources('stream') as $stream) {
                if ((stream_get_meta_data($stream)['uri'] ?? null) === $partialPath) {
                    return true;
                }
            }
            return false;
        };

        \Swoole\Coroutine\run(static function () use ($rendition, &$lookups, &$observed, $hasOpenPartial): void {
            $consumer = Coroutine::create(static function () use ($rendition, &$lookups, &$observed, $hasOpenPartial): void {
                $chunks = $rendition->chunks();
                if (!$chunks instanceof \Generator) {
                    throw new \LogicException('Expected a progressive rendition generator.');
                }
                $observed['first_chunk'] = $chunks->current();
                $observed['file_open_before'] = $hasOpenPartial();
                $before = $lookups;
                // A cancelled response write resumes its consumer the same way: the raw wait
                // returns false, and iteration resumes the producer immediately after its yield.
                $observed['waiting'] = true;
                $observed['wait'] = Coroutine::sleep(10);
                try {
                    $chunks->next();
                    $observed['exception'] = null;
                } catch (CoroutineCanceledException $error) {
                    $observed['exception'] = $error::class;
                }
                $observed['further_lookups'] = $lookups - $before;
                $observed['valid'] = $chunks->valid();
                $observed['file_open_after'] = $hasOpenPartial();
            });
            $deadline = microtime(true) + 2;
            while (!($observed['waiting'] ?? false) && microtime(true) < $deadline) {
                Coroutine::sleep(.001);
            }
            $observed['cancelled'] = Coroutine::cancel($consumer);
        });

        self::assertNotSame('', $observed['first_chunk']);
        self::assertStringStartsWith($observed['first_chunk'], str_repeat('x', 131_072));
        self::assertGreaterThan(strlen($observed['first_chunk']), filesize($partialPath));
        self::assertSame(str_repeat('x', 131_072), file_get_contents($partialPath));
        self::assertTrue($observed['file_open_before']);
        self::assertFalse($observed['wait']);
        self::assertTrue($observed['cancelled']);
        self::assertSame(CoroutineCanceledException::class, $observed['exception']);
        self::assertSame(0, $observed['further_lookups']);
        self::assertFalse($observed['valid']);
        self::assertFalse($observed['file_open_after']);
    }

    public function testPinnedReaderRejectsAReplacementBeforeYieldingMoreBytes(): void
    {
        $generation = 1;
        $this->runtime->method('find')->willReturnCallback(function () use (&$generation): AudioRenditionRuntimeSnapshot {
            $this->write('original', true);
            return $this->snapshot('running', $generation);
        });
        $chunks = $this->cache()->open('track', $this->source, AudioRenditionFormat::Mp3, 192000)->chunks();
        self::assertInstanceOf(\Generator::class, $chunks);
        self::assertSame('original', $chunks->current());
        file_put_contents($this->path() . '.part', 'must not escape', FILE_APPEND);
        $generation = 2;
        $this->expectException(AudioRenditionFailedException::class);
        $chunks->next();
    }

    public function testExpiredOwnershipCannotExposeExistingPartialBytes(): void
    {
        $this->runtime->method('find')->willReturnCallback(function (): AudioRenditionRuntimeSnapshot {
            $this->write('stale', true);
            return $this->snapshot('running', live: false);
        });
        $this->expectException(AudioRenditionFailedException::class);
        $this->cache()->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
    }

    #[DataProvider('copyAndEncodeStarts')]
    public function testQueuedWorkThatNoSlotClaimsReportsBusySlotsWhenTheStartWaitExpires(bool $copy): void
    {
        $this->runtime->method('find')->willReturnCallback(fn (): AudioRenditionRuntimeSnapshot => $this->snapshot('pending', live: false));
        $start = microtime(true);
        try {
            $copy
                ? $this->cache()->openCopy('track', $this->source, hash_file('xxh3', $this->source), 0)
                : $this->cache()->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
            self::fail('Work that no audio slot claims must report busy slots.');
        } catch (AudioRenditionBusyException $error) {
            self::assertStringContainsString('Every audio slot stayed busy', $error->getMessage());
            self::assertLessThan(.5, microtime(true) - $start);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function copyAndEncodeStarts(): iterable
    {
        yield 'encode' => [false];
        yield 'stream copy' => [true];
    }

    public function testClaimedWorkThatNeverStartsFailsWithinTheStartWait(): void
    {
        $this->runtime->method('find')->willReturnCallback(fn (): AudioRenditionRuntimeSnapshot => $this->snapshot('pending'));
        $start = microtime(true);
        try {
            $this->cache()->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
            self::fail('Claimed work that never starts must fail.');
        } catch (AudioRenditionFailedException $error) {
            self::assertStringContainsString('did not start in time', $error->getMessage());
            self::assertLessThan(.5, microtime(true) - $start);
        }
    }

    public function testQueuedWorkThatGetsASlotWithinTheStartWaitStreamsNormally(): void
    {
        $polls = 0;
        $this->runtime->method('find')->willReturnCallback(function () use (&$polls): AudioRenditionRuntimeSnapshot {
            if (++$polls <= 3) {
                return $this->snapshot('pending', live: false);
            }
            if ($polls === 4) {
                $this->write('encoded', true);
                return $this->snapshot('running');
            }
            return $this->complete();
        });
        $rendition = $this->cache(startTimeoutSeconds: 5)->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertFalse($rendition->isComplete());
        $chunks = iterator_to_array($rendition->chunks(), false);
        self::assertSame('encoded', implode('', $chunks));
    }

    public function testSourceChangesSelectAnotherDurableIdentity(): void
    {
        $keys = [];
        $this->runtime->method('find')->willReturnCallback(function () use (&$keys): AudioRenditionRuntimeSnapshot {
            $keys[] = $this->input->key();
            $this->write('finished');
            return $this->snapshot('complete');
        });
        $cache = $this->cache();
        $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        file_put_contents($this->source, 'new source contents');
        $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertCount(2, array_unique($keys));
    }

    public function testFailedRuntimeReturnsItsEncodingErrorBeforeStreaming(): void
    {
        $this->runtime->method('find')->willReturnCallback(fn (): AudioRenditionRuntimeSnapshot => new AudioRenditionRuntimeSnapshot($this->input->key(), $this->input, 'failed', 1, null, null, 'invalid input'));
        $this->expectException(AudioRenditionFailedException::class);
        $this->expectExceptionMessage('invalid input');
        $this->cache()->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
    }

    public function testARenditionThatFailedUnderAnotherAacImplementationIsEncodedAgain(): void
    {
        $format = AudioRenditionFormat::Mp3;
        $signature = $format->sourceSignature($this->source, 192000, filemtime($this->source), filesize($this->source));
        $this->input = new AudioRenditionInput('track', $signature, $this->source, $format, 192000, $this->root . '/audio-renditions/track/' . $signature);
        $row = new class {
            public bool $failed = true;
        };
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('admit')->willReturnCallback(function (AudioRenditionInput $input): AudioRenditionRuntimeSnapshot {
            $this->input = $input;
            return $this->snapshot('pending');
        });
        $runtime->method('find')->willReturnCallback(function () use ($row): AudioRenditionRuntimeSnapshot {
            if ($row->failed) {
                return new AudioRenditionRuntimeSnapshot($this->input->key(), $this->input, 'failed', 1, null, null, 'AAC implementation "Bånder Audio Core" is not available in this FFmpeg build', failedAacImplementation: AacImplementation::Bac);
            }
            $this->write('re-encoded');
            return $this->snapshot('complete');
        });
        $runtime->expects(self::once())->method('resetFailed')->with($this->input->key(), 1, AacImplementation::Ffmpeg)->willReturnCallback(static function () use ($row): bool {
            $row->failed = false;
            return true;
        });
        self::assertSame('re-encoded', file_get_contents($this->cache(1.0, 'ffmpeg', $runtime)->open('track', $this->source, AudioRenditionFormat::Mp3, 192000)->path));
    }

    #[DataProvider('failuresThatStayFailed')]
    public function testAFailureUnderTheSelectedOrNoAacImplementationStaysFailed(?AacImplementation $failedUnder): void
    {
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('admit')->willReturnCallback(function (AudioRenditionInput $input): AudioRenditionRuntimeSnapshot {
            $this->input = $input;
            return $this->snapshot('pending');
        });
        $runtime->method('find')->willReturnCallback(fn (): AudioRenditionRuntimeSnapshot => new AudioRenditionRuntimeSnapshot($this->input->key(), $this->input, 'failed', 1, null, null, 'invalid input', failedAacImplementation: $failedUnder));
        $runtime->expects(self::never())->method('resetFailed');
        $runtime->expects(self::never())->method('resetRefused');
        $this->expectException(AudioRenditionFailedException::class);
        $this->expectExceptionMessage('invalid input');
        $this->cache(aacImplementation: 'bac', runtime: $runtime)->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
    }

    /** @return iterable<string, array{?AacImplementation}> */
    public static function failuresThatStayFailed(): iterable
    {
        yield 'failed under the selected implementation' => [AacImplementation::Bac];
        yield 'failed without an AAC implementation' => [null];
    }

    public function testARequestThatAdmitsARefusalReopensItAtTheAdmittedGeneration(): void
    {
        $row = new class {
            public bool $refused = true;
        };
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('admit')->willReturnCallback(function (AudioRenditionInput $input): AudioRenditionRuntimeSnapshot {
            $this->input = $input;
            return $this->refusal(3);
        });
        $runtime->expects(self::once())->method('resetRefused')->willReturnCallback(function (string $key, int $generation) use ($row): bool {
            self::assertSame($this->input->key(), $key);
            self::assertSame(3, $generation);
            $row->refused = false;
            return true;
        });
        $runtime->expects(self::never())->method('resetFailed');
        $runtime->method('find')->willReturnCallback(function () use ($row): AudioRenditionRuntimeSnapshot {
            if ($row->refused) {
                return $this->refusal(3);
            }
            $this->write('encoded', generation: 4);
            return $this->snapshot('complete', 4);
        });
        $rendition = $this->cache(1.0, runtime: $runtime)->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertSame('encoded', file_get_contents($rendition->path));
    }

    #[DataProvider('refusalsThatLandWhileARequestWaits')]
    public function testARefusalThatLandsWhileARequestWaitsFailsItWithTheStoredMessage(string $admittedState, int $refusedGeneration): void
    {
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('admit')->willReturnCallback(function (AudioRenditionInput $input) use ($admittedState): AudioRenditionRuntimeSnapshot {
            $this->input = $input;
            return $this->snapshot($admittedState);
        });
        $runtime->expects(self::never())->method('resetRefused');
        $runtime->expects(self::never())->method('resetFailed');
        $runtime->method('find')->willReturnCallback(fn (): AudioRenditionRuntimeSnapshot => $this->refusal($refusedGeneration));
        $this->expectException(AudioRenditionFailedException::class);
        $this->expectExceptionMessage('the source audio codec could not be identified');
        $this->cache(1.0, runtime: $runtime)->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
    }

    /** @return iterable<string, array{string, int}> */
    public static function refusalsThatLandWhileARequestWaits(): iterable
    {
        yield 'admitted pending, refused by the attempt that claims it' => ['pending', 2];
        yield 'admitted while the attempt probes, refused at its generation' => ['running', 1];
    }

    public function testARequestThatReopenedARefusalWaitsOnOneAttemptOnly(): void
    {
        $row = new class {
            public int $generation = 1;
        };
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('admit')->willReturnCallback(function (AudioRenditionInput $input): AudioRenditionRuntimeSnapshot {
            $this->input = $input;
            return $this->refusal(1);
        });
        $runtime->expects(self::once())->method('resetRefused')->with(self::anything(), 1)->willReturnCallback(static function () use ($row): bool {
            // A worker claims the reopened row and the next attempt is refused too.
            $row->generation = 2;
            return true;
        });
        $runtime->method('find')->willReturnCallback(fn (): AudioRenditionRuntimeSnapshot => $this->refusal($row->generation, 'refused by the next attempt'));
        $this->expectException(AudioRenditionFailedException::class);
        $this->expectExceptionMessage('refused by the next attempt');
        $this->cache(1.0, runtime: $runtime)->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
    }

    public function testTwoRequestsThatFindOneRefusalFollowOneAttempt(): void
    {
        $row = new class {
            public string $state = 'failed';
            public int $generation = 1;
            public int $attempts = 0;
        };
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        // Both requests were admitted before either reopened the refusal.
        $runtime->method('admit')->willReturnCallback(function (AudioRenditionInput $input): AudioRenditionRuntimeSnapshot {
            $this->input = $input;
            return $this->refusal(1);
        });
        $resets = [];
        $runtime->expects(self::exactly(2))->method('resetRefused')->willReturnCallback(static function (string $key, int $generation) use ($row, &$resets): bool {
            $won = $row->state === 'failed' && $row->generation === $generation;
            if ($won) {
                $row->state = 'pending';
            }
            $resets[] = $won;
            return $won;
        });
        $runtime->method('find')->willReturnCallback(function () use ($row): AudioRenditionRuntimeSnapshot {
            if ($row->state === 'pending') {
                // A worker claims the reopened row and completes it.
                ++$row->attempts;
                $row->state = 'complete';
                $row->generation = 2;
                $this->write('encoded once', generation: 2);
            }
            return $row->state === 'failed' ? $this->refusal($row->generation) : $this->snapshot($row->state, $row->generation);
        });
        $cache = $this->cache(1.0, runtime: $runtime);
        $first = $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        $second = $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertSame([true, false], $resets);
        self::assertSame(1, $row->attempts);
        self::assertSame($first->path, $second->path);
        self::assertSame('encoded once', file_get_contents($second->path));
    }

    public function testAStartWaitThatEndsWhileTheAttemptProbesReportsTheStartTimeoutAndTheNextRequestRetries(): void
    {
        $row = new class {
            public string $state = 'running';
        };
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('admit')->willReturnCallback(function (AudioRenditionInput $input) use ($row): AudioRenditionRuntimeSnapshot {
            $this->input = $input;
            return $row->state === 'failed' ? $this->refusal(1) : $this->snapshot('pending');
        });
        $runtime->expects(self::once())->method('resetRefused')->with(self::anything(), 1)->willReturnCallback(static function () use ($row): bool {
            $row->state = 'pending';
            return true;
        });
        $runtime->method('find')->willReturnCallback(function () use ($row): AudioRenditionRuntimeSnapshot {
            if ($row->state === 'pending') {
                $row->state = 'complete';
                $this->write('encoded', generation: 2);
            }
            return match ($row->state) {
                'complete' => $this->snapshot('complete', 2),
                'failed' => $this->refusal(1),
                // The attempt is still probing the source: running, with no output yet.
                default => $this->snapshot('running'),
            };
        });
        try {
            $this->cache(runtime: $runtime)->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
            self::fail('A start wait that ends during the probes must time out.');
        } catch (AudioRenditionFailedException $error) {
            self::assertStringContainsString('did not start in time', $error->getMessage());
        }
        $row->state = 'failed';
        $rendition = $this->cache(1.0, runtime: $runtime)->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertSame('encoded', file_get_contents($rendition->path));
    }

    #[DataProvider('evictionResetResults')]
    public function testEvictedCompletedRenditionIsRebuiltWithoutChangingTheSource(bool $resetWon): void
    {
        $generation = 1;
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('admit')->willReturnCallback(function (AudioRenditionInput $input): AudioRenditionRuntimeSnapshot {
            $this->input = $input;
            return $this->snapshot('complete');
        });
        $runtime->method('find')->willReturnCallback(function () use (&$generation): AudioRenditionRuntimeSnapshot {
            return $this->snapshot('complete', $generation);
        });
        $runtime->expects(self::once())->method('resetCompleted')->willReturnCallback(function (string $key, int $observedGeneration) use (&$generation, $resetWon): bool {
            self::assertSame($this->input->key(), $key);
            self::assertSame(1, $observedGeneration);
            $generation = 2;
            mkdir(dirname($this->path(2)), 0700, true);
            file_put_contents($this->path(2), 'rebuilt');
            return $resetWon;
        });
        $this->runtime = $runtime;
        // Establish the canonical source identity without starting a local encoder.
        $modified = filemtime($this->source);
        $size = filesize($this->source);
        self::assertIsInt($modified);
        self::assertIsInt($size);
        $signature = AudioRenditionFormat::Mp3->sourceSignature($this->source, 192000, $modified, $size);
        $this->input = new AudioRenditionInput('track', $signature, $this->source, AudioRenditionFormat::Mp3, 192000, $this->root . '/audio-renditions/track/' . $signature);
        $this->write('original');
        // The rebuilt generation is found on the second poll, after the reset; the default 10 ms
        // start wait can expire during the first pass on a loaded host.
        $cache = $this->cache(startTimeoutSeconds: 5);
        $first = $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertSame('original', file_get_contents($first->path));
        (new TranscodeFileStorage(new SegmentFileResolver($this->root)))->deleteDirectory($this->root . '/audio-renditions/track');
        $rebuilt = $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertSame('rebuilt', file_get_contents($rebuilt->path));
        self::assertStringContainsString('/generation-2/', $rebuilt->path);
    }

    /** @return iterable<string, array{bool}> */
    public static function evictionResetResults(): iterable
    {
        yield 'this request resets the completed generation' => [true];
        yield 'another request already reset and rebuilt it' => [false];
    }

    public function testReadOnlyMissNeverAdmitsOrResetsWork(): void
    {
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->expects(self::never())->method('admit');
        $runtime->expects(self::never())->method('resetCompleted');
        $runtime->method('find')->willReturn(null);
        $this->runtime = $runtime;
        self::assertNull($this->cache()->findComplete('track', $this->source, AudioRenditionFormat::Mp3, 192000));
    }

    public function testReadOnlyLookupRequiresCompleteExistingGeneration(): void
    {
        $format = AudioRenditionFormat::Mp3;
        $signature = $format->sourceSignature($this->source, 192000, filemtime($this->source), filesize($this->source));
        $this->input = new AudioRenditionInput('track', $signature, $this->source, $format, 192000, $this->root . '/audio-renditions/track/' . $signature);
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->expects(self::never())->method('admit');
        $runtime->expects(self::never())->method('resetCompleted');
        $runtime->method('find')->willReturnCallback(fn (): AudioRenditionRuntimeSnapshot => $this->snapshot('complete'));
        $this->runtime = $runtime;
        self::assertNull($this->cache()->findComplete('track', $this->source, $format, 192000));
        $this->write('finished');
        $hit = $this->cache()->findComplete('track', $this->source, $format, 192000);
        self::assertNotNull($hit);
        self::assertSame('finished', file_get_contents($hit->path));
        unlink($this->source);
        self::assertNull($this->cache()->findComplete('track', $this->source, $format, 192000));
        file_put_contents($this->source, 'changed source');
    }

    public function testRemuxMissingArtifactIsTerminalWithoutAdmission(): void
    {
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->expects(self::never())->method('admit');
        $runtime->expects(self::never())->method('resetCompleted');
        $runtime->method('find')->willReturn(null);
        $cache = new AudioRenditionCache(new MediaExecutionPolicy(new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)), new SegmentFileResolver($this->root), $runtime, new NullLogger(), $this->settings(), $this->database());
        $this->expectException(MediaEncodingProhibitedException::class);
        $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
    }

    public function testRemuxServesCompletedArtifactWithoutAdmission(): void
    {
        $format = AudioRenditionFormat::Mp3;
        $signature = $format->sourceSignature($this->source, 192000, filemtime($this->source), filesize($this->source));
        $this->input = new AudioRenditionInput('track', $signature, $this->source, $format, 192000, $this->root . '/audio-renditions/track/' . $signature);
        $this->write('finished');
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->expects(self::never())->method('admit');
        $runtime->expects(self::never())->method('resetCompleted');
        $runtime->method('find')->willReturnCallback(fn (): AudioRenditionRuntimeSnapshot => $this->snapshot('complete'));
        $cache = new AudioRenditionCache(new MediaExecutionPolicy(new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)), new SegmentFileResolver($this->root), $runtime, new NullLogger(), $this->settings(), $this->database());
        self::assertSame('finished', file_get_contents($cache->open('track', $this->source, $format, 192000)->path));
    }

    public function testEmptyCompletedArtifactIsAReadOnlyMiss(): void
    {
        $format = AudioRenditionFormat::Mp3;
        $signature = $format->sourceSignature($this->source, 192000, filemtime($this->source), filesize($this->source));
        $this->input = new AudioRenditionInput('track', $signature, $this->source, $format, 192000, $this->root . '/audio-renditions/track/' . $signature);
        $this->runtime->method('find')->willReturnCallback(fn (): AudioRenditionRuntimeSnapshot => $this->snapshot('complete'));
        $this->write('');
        self::assertNull($this->cache()->findComplete('track', $this->source, $format, 192000));
    }

    /** @param \Closure(self): AudioRenditionRuntimeSnapshot $row what the database holds of the work, whichever it is */
    private function endedRuntime(\Closure $row): AudioRenditionRuntimePort&MockObject
    {
        $format = AudioRenditionFormat::Opus;
        $signature = $format->sourceSignature($this->source, 128_000, (int) filemtime($this->source), (int) filesize($this->source));
        $this->input = new AudioRenditionInput('part', $signature, $this->source, $format, 128_000, $this->root . '/audio-renditions/part/' . $signature);
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('find')->willReturnCallback(fn (): AudioRenditionRuntimeSnapshot => $row($this));

        return $runtime;
    }

    private function prepared(AudioRenditionCache $cache): ?AudioRendition
    {
        return $cache->prepare(new Uuid(), 'part', $this->source, AudioRenditionFormat::Opus, 128_000, 3_600_000);
    }

    /** @param float $lookSeconds between two looks at the row, 0 for one with every look at the files */
    private function cache(
        float $startTimeoutSeconds = .01,
        string $aacImplementation = 'bac',
        (AudioRenditionRuntimePort&Stub)|null $runtime = null,
        float $lookSeconds = 0,
        PooledConnection $connection = new PooledConnection(),
    ): AudioRenditionCache {
        $runtime ??= $this->runtime;
        $runtime->method('watch')->willReturnCallback($runtime->find(...));

        return new AudioRenditionCache(new MediaExecutionPolicy(new DeploymentProfile()), new SegmentFileResolver($this->root), $runtime, new NullLogger(), $this->settings($aacImplementation), $this->database($connection), pollIntervalSeconds: .001, startTimeoutSeconds: $startTimeoutSeconds, lookSeconds: $lookSeconds);
    }

    private function database(PooledConnection $connection = new PooledConnection()): PooledDatabase
    {
        return new PooledDatabase($this->createStub(EntityManagerInterface::class), $connection, new EventManager(), new Swoole());
    }

    private function settings(string $aacImplementation = 'bac'): SystemSettingsPortInterface
    {
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturnCallback(static fn (string $key): string => $key === TranscodeSettingDefinitions::AAC_IMPLEMENTATION ? $aacImplementation : throw new \LogicException($key));
        return $settings;
    }

    /** The running generation renamed its partial output into place and completed. */
    private function complete(): AudioRenditionRuntimeSnapshot
    {
        if (is_file($this->path() . '.part')) {
            rename($this->path() . '.part', $this->path());
        }
        return $this->snapshot('complete');
    }

    private function refusal(int $generation, string $error = 'the source audio codec could not be identified'): AudioRenditionRuntimeSnapshot
    {
        return new AudioRenditionRuntimeSnapshot($this->input->key(), $this->input, 'failed', $generation, null, null, $error, failureRetryable: true);
    }

    private function snapshot(string $state, int $generation = 1, bool $live = true): AudioRenditionRuntimeSnapshot
    {
        $path = $this->path($generation);
        return new AudioRenditionRuntimeSnapshot($this->input->key(), $this->input, $state, $generation, $state === 'pending' ? null : $path . '.part', $state === 'pending' ? null : $path, null, $live);
    }

    private function path(int $generation = 1): string
    {
        return $this->input->outputDirectory . '/generation-' . $generation . '/' . $this->input->sourceSignature;
    }

    private function write(string $bytes, bool $partial = false, int $generation = 1): void
    {
        $directory = dirname($this->path($generation));
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        file_put_contents($this->path($generation) . ($partial ? '.part' : ''), $bytes);
    }
}
