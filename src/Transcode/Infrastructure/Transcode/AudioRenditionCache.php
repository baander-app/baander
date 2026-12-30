<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Transcode;

use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\Async;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\DTO\AudioRenditionRuntimeSnapshot;
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Exception\AudioRenditionFailedException;
use App\Transcode\Application\Port\AudioRendition;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Infrastructure\Doctrine\PooledDatabase;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use Generator;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

/** Admits durable shared work and follows only its accepted execution generation. */
final class AudioRenditionCache implements AudioRenditionPortInterface
{
    private const int CHUNK_BYTES = 65_536;

    /** How exactly a finished file records its last use. */
    private const int MARK_SECONDS = 3600;

    public function __construct(
        private readonly MediaExecutionPolicy $executionPolicy,
        private readonly SegmentFileResolver $paths,
        private readonly AudioRenditionRuntimePort $runtime,
        private readonly LoggerInterface $logger,
        private readonly SystemSettingsPortInterface $settings,
        private readonly PooledDatabase $database,
        private readonly float $pollIntervalSeconds = 0.05,
        private readonly float $startTimeoutSeconds = 60.0,
        /** Between two looks at the row; the file is looked for more often. */
        private readonly float $lookSeconds = 1.0,
    ) {}

    public function findComplete(string $trackKey, string $sourcePath, AudioRenditionFormat $format, int $bitrate): ?AudioRendition
    {
        $input = $this->input($trackKey, $sourcePath, $format, $bitrate);
        return $input === null ? null : $this->completed($input, $this->runtime->find($input->key()));
    }

    private function completed(AudioRenditionInput $input, ?AudioRenditionRuntimeSnapshot $current): ?AudioRendition
    {
        if ($current === null || $current->state !== 'complete') {
            return null;
        }
        try {
            $this->validatePaths($current);
        } catch (AudioRenditionFailedException) {
            return null;
        }
        return $this->publishedRendition($input, (string) $current->finalPath);
    }

    private function publishedRendition(AudioRenditionInput $input, string $finalPath): ?AudioRendition
    {
        if (self::writtenBytes($finalPath) === 0 || !is_readable($finalPath)) {
            return null;
        }
        self::markUse($finalPath);

        return AudioRendition::complete($input->format, $finalPath, $input->mode === 'copy' ? 'audio/mp4' : null);
    }

    /**
     * The cache sweep goes by the time of the last access, which a mount may not keep by itself. The time of the last
     * modification stays: it is the Last-Modified of the response, and with another one a player that asks for the
     * next bytes gets the whole file.
     */
    private static function markUse(string $path): void
    {
        $modified = @filemtime($path);
        if ($modified !== false && (int) @fileatime($path) < time() - self::MARK_SECONDS) {
            @touch($path, $modified, time());
        }
    }

    private static function writtenBytes(string $path): int
    {
        clearstatcache(true, $path);

        return is_file($path) ? (int) @filesize($path) : 0;
    }

    /** @return array{int, int}|null modification time and size, or null when the source cannot be read */
    private static function sourceStat(string $sourcePath): ?array
    {
        clearstatcache(true, $sourcePath);
        $modified = @filemtime($sourcePath);
        $size = @filesize($sourcePath);
        return $modified === false || $size === false ? null : [$modified, $size];
    }

    private function input(string $trackKey, string $sourcePath, AudioRenditionFormat $format, int $bitrate, ?int $lengthMs = null): ?AudioRenditionInput
    {
        $bitrate = $format->supportedBitrate($bitrate);
        $stat = self::sourceStat($sourcePath);
        if ($stat === null) {
            return null;
        }
        [$modified, $size] = $stat;
        $signature = $format->sourceSignature($sourcePath, $bitrate, $modified, $size);
        return new AudioRenditionInput($trackKey, $signature, $sourcePath, $format, $bitrate, $this->paths->resolveAudioRenditionPath($trackKey, $signature), lengthMs: $lengthMs);
    }

    public function findCompleteCopy(
        string $trackKey,
        string $sourcePath,
        string $sourceHash,
        int $streamIndex,
        AudioRenditionFormat $codec = AudioRenditionFormat::Aac,
    ): ?AudioRendition {
        $input = $this->copyInput($trackKey, $sourcePath, $sourceHash, $streamIndex, $codec);
        return $input === null ? null : $this->completed($input, $this->runtime->find($input->key()));
    }

    public function openCopy(
        string $trackKey,
        string $sourcePath,
        string $sourceHash,
        int $streamIndex,
        AudioRenditionFormat $codec = AudioRenditionFormat::Aac,
    ): AudioRendition {
        $this->executionPolicy->assertAllowed(MediaOperation::AudioStreamCopy);
        return $this->openInput($this->copyInput($trackKey, $sourcePath, $sourceHash, $streamIndex, $codec));
    }

    public function prepareCopy(
        string $trackKey,
        string $sourcePath,
        string $sourceHash,
        int $streamIndex,
        AudioRenditionFormat $codec = AudioRenditionFormat::Aac,
    ): ?AudioRendition {
        return $this->queue($this->copyInput($trackKey, $sourcePath, $sourceHash, $streamIndex, $codec), MediaOperation::AudioStreamCopy);
    }

    public function openPreparedCopy(
        string $trackKey,
        string $sourcePath,
        string $sourceHash,
        int $streamIndex,
        AudioRenditionFormat $codec = AudioRenditionFormat::Aac,
    ): ?AudioRendition {
        return $this->await($this->copyInput($trackKey, $sourcePath, $sourceHash, $streamIndex, $codec), isPrepared: true);
    }

    private function copyInput(string $trackKey, string $sourcePath, string $sourceHash, int $streamIndex, AudioRenditionFormat $codec): ?AudioRenditionInput
    {
        $stat = self::sourceStat($sourcePath);
        if ($stat === null) {
            return null;
        }
        [$modified, $size] = $stat;
        $signature = AudioRenditionInput::copySourceSignature($sourcePath, $sourceHash, $streamIndex, $modified, $size, $codec);
        return new AudioRenditionInput($trackKey, $signature, $sourcePath, $codec, null,
            $this->paths->resolveAudioRenditionPath($trackKey, $signature), 'copy', $streamIndex, 'mp4', $sourceHash);
    }

    public function open(string $trackKey, string $sourcePath, AudioRenditionFormat $format, int $bitrate): AudioRendition
    {
        if (!$this->executionPolicy->permits(MediaOperation::AudioEncode)) {
            $complete = $this->findComplete($trackKey, $sourcePath, $format, $bitrate);
            if ($complete !== null) {
                return $complete;
            }
            $this->executionPolicy->assertAllowed(MediaOperation::AudioEncode);
        }
        return $this->openInput($this->input($trackKey, $sourcePath, $format, $bitrate));
    }

    public function prepare(Uuid $member, string $trackKey, string $sourcePath, AudioRenditionFormat $format, int $bitrate, int $lengthMs): ?AudioRendition
    {
        return $this->queue($this->input($trackKey, $sourcePath, $format, $bitrate, $lengthMs), MediaOperation::AudioEncode, $member);
    }

    public function openPrepared(string $trackKey, string $sourcePath, AudioRenditionFormat $format, int $bitrate): ?AudioRendition
    {
        return $this->await($this->input($trackKey, $sourcePath, $format, $bitrate), isPrepared: true);
    }

    private function queue(?AudioRenditionInput $input, MediaOperation $operation, ?Uuid $member = null): ?AudioRendition
    {
        $input ??= $this->failUnreadable();
        $current = $this->runtime->find($input->key());
        $complete = $this->completed($input, $current);
        if ($complete !== null) {
            return $complete;
        }
        $this->executionPolicy->assertAllowed($operation);
        if ($current?->state === 'failed' && !$this->isTriedAgain($current)) {
            $this->fail($current->error ?? 'the encoder failed');
        }
        $ended = in_array($current?->state, ['complete', 'failed'], true) ? $current->generation : null;
        if (!$this->runtime->enqueue($input, $member, $ended)) {
            throw new AudioRenditionBusyException('The member has as many unfinished conversions as one may have.');
        }

        return null;
    }

    /** A client asks again and again while its work is queued, so a passing trouble is left some time to pass. */
    private function isTriedAgain(AudioRenditionRuntimeSnapshot $failed): bool
    {
        return $failed->failureRetryable ? !$failed->failedLately : $this->failedUnderAnotherAacImplementation($failed);
    }

    private function admit(AudioRenditionInput $input): AudioRenditionRuntimeSnapshot
    {
        try {
            $admitted = $this->runtime->admit($input);
        } catch (Throwable $error) {
            $this->fail($error->getMessage());
        }
        $this->retryRefusal($admitted);

        return $admitted;
    }

    private function openInput(?AudioRenditionInput $input): AudioRendition
    {
        $input ??= $this->failUnreadable();
        $this->admit($input);

        return $this->await($input, isPrepared: false) ?? throw new LogicException('Only prepared work can be missing.');
    }

    /**
     * Waits for the first bytes of an encode, or for the whole of a copy. Output of the expected attempt calls for a
     * look at the row, which alone says whether it counts; without output the row is looked at about once a second.
     * Between two looks the request holds no connection, so waiting requests cannot use up the web worker's few.
     *
     * @param bool $isPrepared whether another request asked for the work, so that this one neither begins nor repeats it
     */
    private function await(?AudioRenditionInput $input, bool $isPrepared): ?AudioRendition
    {
        $input ??= $this->failUnreadable();
        $deadline = microtime(true) + $this->startTimeoutSeconds;
        $lookAt = 0.0;
        $current = null;
        while (true) {
            if (microtime(true) >= $lookAt || ($current !== null && self::hasOutput($current))) {
                $current = $this->runtime->watch($input->key()) ?? ($isPrepared ? null : $this->admit($input));
                $rendition = $current === null ? null : $this->ready($input, $current);
                if ($rendition !== null || $current === null || ($isPrepared && $current->state === 'complete')) {
                    $this->database->release();

                    return $rendition;
                }
                $isReopened = !$isPrepared && $this->reopen($current);
                if ($current->state === 'failed' && !$isReopened) {
                    $this->fail($current->error ?? 'the encoder failed');
                }
                if (microtime(true) >= $deadline) {
                    $this->endWait($input, $current);
                }
                $this->database->release();
                $lookAt = $isReopened ? 0.0 : min(microtime(true) + $this->lookSeconds, $deadline);
            }
            Async::sleep($this->pollIntervalSeconds);
        }
    }

    private function ready(AudioRenditionInput $input, AudioRenditionRuntimeSnapshot $current): ?AudioRendition
    {
        if ($current->state === 'complete') {
            $this->validatePaths($current);

            return $this->publishedRendition($input, (string) $current->finalPath);
        }
        if ($current->state !== 'running') {
            return null;
        }
        if (!$current->ownershipLive) {
            $this->fail('the audio encoder lost ownership');
        }
        $this->validatePaths($current);

        return $input->mode === 'encode' && self::hasOutput($current)
            ? AudioRendition::progressive($input->format, $this->follow($current))
            : null;
    }

    /** Whether there is something to send: the first bytes of an encode, or the whole of a copy. */
    private static function hasOutput(AudioRenditionRuntimeSnapshot $current): bool
    {
        $path = $current->expectedPath();

        return self::writtenBytes($path) > 0
            || ($current->input->mode === 'encode' && self::writtenBytes($path . SegmentFileResolver::PARTIAL_SUFFIX) > 0);
    }

    /** Whether work that has ended without a rendition to send is queued again. */
    private function reopen(AudioRenditionRuntimeSnapshot $current): bool
    {
        if ($current->state === 'complete') {
            $this->runtime->resetCompleted($current->key, $current->generation);

            return true;
        }

        return $current->state === 'failed' && $this->retryUnderCurrentAacImplementation($current);
    }

    private function endWait(AudioRenditionInput $input, AudioRenditionRuntimeSnapshot $current): never
    {
        if ($current->state === 'pending' && !$current->ownershipLive) {
            $this->busy('Every audio slot stayed busy for the whole start wait.');
        }
        // A copy has nothing to send before its end, which a long file on a slow disk reaches later.
        if ($current->state === 'running' && $input->mode === 'copy') {
            $this->busy('The stream copy still runs after the whole start wait.');
        }
        $this->fail('the encode did not start in time');
    }

    /**
     * A refusal stored before this request arrived is attempted again; one that lands while the
     * request waits ends it with the refusal's message, so a request waits on at most one attempt.
     * The reopen is a compare-and-swap on the admitted generation, which every claim raises: it
     * never reopens a later attempt's refusal, and of concurrent requests that found one refusal
     * only the first reopens it.
     */
    private function retryRefusal(AudioRenditionRuntimeSnapshot $admitted): void
    {
        if ($admitted->state === 'failed' && $admitted->failureRetryable) {
            $this->runtime->resetRefused($admitted->key, $admitted->generation);
        }
    }

    /**
     * A rendition that failed under another AAC implementation than the one now selected is
     * encoded again, so switching the setting recovers it; the reset is a compare-and-swap on
     * the observed generation, and losing it to a concurrent request leaves the retry to that one.
     */
    private function retryUnderCurrentAacImplementation(AudioRenditionRuntimeSnapshot $failed): bool
    {
        if (!$this->failedUnderAnotherAacImplementation($failed)) {
            return false;
        }
        $this->runtime->resetFailed($failed->key, $failed->generation, $this->aacImplementation());

        return true;
    }

    private function failedUnderAnotherAacImplementation(AudioRenditionRuntimeSnapshot $failed): bool
    {
        return $failed->failedAacImplementation !== null && $failed->failedAacImplementation !== $this->aacImplementation();
    }

    private function aacImplementation(): AacImplementation
    {
        return AacImplementation::from((string) $this->settings->get(TranscodeSettingDefinitions::AAC_IMPLEMENTATION));
    }

    /**
     * The bytes of one attempt. Its open file is never another attempt's, so only the end depends on the row: an
     * attempt that stopped has none. The row is looked at about once a second, without a connection in between, and
     * at once when the file has got its final name.
     *
     * @return Generator<int, string>
     */
    private function follow(AudioRenditionRuntimeSnapshot $pinned): Generator
    {
        $handle = null;
        $isComplete = false;
        $lookAt = 0.0;
        try {
            while (true) {
                if (!$isComplete && microtime(true) >= $lookAt) {
                    $isComplete = $this->hasCompleted($pinned);
                    $this->database->release();
                    $lookAt = microtime(true) + $this->lookSeconds;
                }
                // Rename may happen between either open; both names refer to this generation.
                $handle ??= @fopen((string) $pinned->partialPath, 'rb') ?: @fopen((string) $pinned->finalPath, 'rb') ?: null;
                $chunk = $handle === null ? '' : fread($handle, self::CHUNK_BYTES);
                if ($chunk === false) {
                    $this->fail('the audio rendition cannot be read');
                }
                if ($chunk !== '') {
                    yield $chunk;
                    Async::throwIfCanceled();
                    continue;
                }
                if ($isComplete) {
                    if ($handle === null) {
                        $this->fail('the completed rendition is missing');
                    }

                    return;
                }
                if ($handle !== null) {
                    fseek($handle, 0, SEEK_CUR);
                }
                if (self::writtenBytes((string) $pinned->finalPath) > 0) {
                    $lookAt = 0.0;
                }
                Async::sleep($this->pollIntervalSeconds);
            }
        } finally {
            if ($handle !== null) {
                fclose($handle);
            }
        }
    }

    /** Whether the attempt has published its whole output; one that stopped or lost its worker never will. */
    private function hasCompleted(AudioRenditionRuntimeSnapshot $pinned): bool
    {
        $current = $this->runtime->find($pinned->key);
        if ($current === null || $current->generation !== $pinned->generation
            || $current->partialPath !== $pinned->partialPath || $current->finalPath !== $pinned->finalPath
            || !in_array($current->state, ['running', 'complete'], true)
            || ($current->state !== 'complete' && !$current->ownershipLive)
        ) {
            $this->fail('the audio rendition generation stopped or lost ownership');
        }
        $this->validatePaths($current);

        return $current->state === 'complete';
    }

    private function validatePaths(AudioRenditionRuntimeSnapshot $runtime): void
    {
        $final = $runtime->generationDirectory() . '/' . $runtime->input->sourceSignature;
        if ($runtime->finalPath !== $final || $runtime->partialPath !== $final . SegmentFileResolver::PARTIAL_SUFFIX) {
            $this->fail('the accepted rendition paths are invalid');
        }
        try {
            $this->paths->resolvePath($final);
            $this->paths->resolvePath($final . SegmentFileResolver::PARTIAL_SUFFIX);
        } catch (Throwable $error) {
            $this->fail($error->getMessage());
        }
    }

    /** The work is not done within the start wait and goes on; a later request finds it. */
    private function busy(string $why): never
    {
        $this->logger->warning('Audio rendition start waited {seconds} seconds; the work goes on: {why}', ['seconds' => $this->startTimeoutSeconds, 'why' => $why]);
        throw new AudioRenditionBusyException($why);
    }

    private function failUnreadable(): never
    {
        $this->fail('the source file cannot be read');
    }

    private function fail(string $reason): never
    {
        $this->logger->error('Audio rendition failed: {reason}', ['reason' => $reason]);
        throw new AudioRenditionFailedException('Audio transcoding failed: ' . $reason);
    }
}
