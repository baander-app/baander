<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Infrastructure\Swoole\CoroutineCanceledException;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\DTO\AudioRenditionRuntimeSnapshot;
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Exception\AudioRenditionFailedException;
use App\Transcode\Application\Exception\MediaEncodingProhibitedException;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
use App\Transcode\Infrastructure\Transcode\AudioRenditionCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Swoole\Coroutine;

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

    public function testPreparingAnEncodeAsksForItOnceAndDoesNotWait(): void
    {
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('find')->willReturnCallback(fn (): ?AudioRenditionRuntimeSnapshot => isset($this->input) ? $this->snapshot('running') : null);
        $runtime->expects(self::exactly(2))->method('admit')->willReturnCallback(function (AudioRenditionInput $input): AudioRenditionRuntimeSnapshot {
            $state = isset($this->input) ? 'running' : 'pending';
            $this->input = $input;
            return $this->snapshot($state);
        });
        $cache = $this->cache(startTimeoutSeconds: 5, runtime: $runtime);

        $start = microtime(true);
        self::assertNull($cache->prepare('part', $this->source, AudioRenditionFormat::Opus, 128_000));
        self::assertNull($cache->prepare('part', $this->source, AudioRenditionFormat::Opus, 128_000));

        self::assertLessThan(1, microtime(true) - $start);
        self::assertSame(['encode', AudioRenditionFormat::Opus, 128_000], [$this->input->mode, $this->input->format, $this->input->bitrate]);
    }

    public function testPreparingACompleteEncodeReturnsItWithoutAskingAgain(): void
    {
        $runtime = $this->createMock(AudioRenditionRuntimePort::class);
        $runtime->method('admit')->willReturnCallback(function (AudioRenditionInput $input): AudioRenditionRuntimeSnapshot {
            $this->input = $input;
            return $this->snapshot('pending');
        });
        $runtime->method('find')->willReturnCallback(function (): ?AudioRenditionRuntimeSnapshot {
            return isset($this->input) ? $this->complete() : null;
        });
        $cache = $this->cache(runtime: $runtime);
        self::assertNull($cache->prepare('part', $this->source, AudioRenditionFormat::Opus, 128_000));
        $this->write('encoded');
        $runtime->expects(self::never())->method('admit');

        $complete = $cache->prepare('part', $this->source, AudioRenditionFormat::Opus, 128_000);

        self::assertNotNull($complete);
        self::assertSame('encoded', file_get_contents((string) $complete->path));
    }

    public function testPreparingAnEncodeThatFailedForGoodSaysSo(): void
    {
        $runtime = $this->createStub(AudioRenditionRuntimePort::class);
        $runtime->method('admit')->willReturnCallback(static fn (AudioRenditionInput $input): AudioRenditionRuntimeSnapshot
            => new AudioRenditionRuntimeSnapshot($input->key(), $input, 'failed', 1, null, null, 'invalid input'));

        $this->expectException(AudioRenditionFailedException::class);
        $this->expectExceptionMessage('invalid input');
        $this->cache(runtime: $runtime)->prepare('part', $this->source, AudioRenditionFormat::Opus, 128_000);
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
        $cache = new AudioRenditionCache(new MediaExecutionPolicy(new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)), new SegmentFileResolver($this->root), $runtime, new NullLogger(), $this->settings());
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
        $cache = new AudioRenditionCache(new MediaExecutionPolicy(new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)), new SegmentFileResolver($this->root), $runtime, new NullLogger(), $this->settings());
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

    private function cache(float $startTimeoutSeconds = .01, string $aacImplementation = 'bac', ?AudioRenditionRuntimePort $runtime = null): AudioRenditionCache
    {
        return new AudioRenditionCache(new MediaExecutionPolicy(new DeploymentProfile()), new SegmentFileResolver($this->root), $runtime ?? $this->runtime, new NullLogger(), $this->settings($aacImplementation), pollIntervalSeconds: .001, startTimeoutSeconds: $startTimeoutSeconds);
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
