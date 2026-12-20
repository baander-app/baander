<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Transcode;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Application\DTO\AudioRenditionClaim;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\FFmpeg\AacImplementationProbe;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/** Coordinates one remote audio attempt and publishes while holding ownership. */
final class AudioRenditionExecutor
{
    private const int TIMEOUT_SECONDS = 3600;
    private const int PROBE_TIMEOUT_SECONDS = 60;
    /** The reason native execution gives for a command it stopped at its deadline. */
    private const string DEADLINE_EXCEEDED = 'Native execution deadline exceeded.';

    public function __construct(
        private readonly MediaExecutionPolicy $executionPolicy,
        private readonly AudioRenditionRuntimePort $runtime,
        private readonly LoggerInterface $logger,
        private readonly SystemSettingsPortInterface $settings,
        private readonly AacImplementationProbe $aacProbe,
        private readonly string $ffmpegPath,
        private readonly string $ffprobePath = '/usr/bin/ffprobe',
    ) {}

    /** @param callable(): bool $stopRequested */
    public function run(AudioRenditionClaim $claim, callable $stopRequested): void
    {
        $input = $claim->runtime->input;
        $lock = null;
        $final = $claim->runtime->generationDirectory() . '/' . $input->sourceSignature;
        $partial = $final . SegmentFileResolver::PARTIAL_SUFFIX;
        $aacUsed = null;
        try {
            $this->executionPolicy->assertAllowed($input->mode === 'copy' ? MediaOperation::AudioStreamCopy : MediaOperation::AudioEncode);
            clearstatcache(true, $input->sourcePath);
            $modified = @filemtime($input->sourcePath);
            $size = @filesize($input->sourcePath);
            $signature = $modified === false || $size === false ? null : ($input->mode === 'copy'
                ? AudioRenditionInput::copySourceSignature($input->sourcePath, (string) $input->sourceHash, (int) $input->streamIndex, $modified, $size)
                : $input->format->sourceSignature($input->sourcePath, (int) $input->bitrate, $modified, $size));
            if ($signature !== $input->sourceSignature) {
                throw new RuntimeException('the admitted audio source changed before encoding');
            }
            $directory = $claim->runtime->generationDirectory();
            if (!is_dir($input->outputDirectory) && !@mkdir($input->outputDirectory, 0755, true) && !is_dir($input->outputDirectory)) {
                throw new RuntimeException('Unable to create the audio rendition directory.');
            }
            $lock = @fopen($input->outputDirectory . '.lock', 'c');
            if ($lock === false) {
                throw new RuntimeException('Unable to open the audio rendition lock.');
            }
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                $this->runtime->defer($claim);
                return;
            }
            if ($stopRequested()) {
                $this->runtime->defer($claim);
                return;
            }
            if (!is_dir($directory) && !@mkdir($directory, 0755) && !is_dir($directory)) {
                throw new RuntimeException('Unable to create the audio generation directory.');
            }
            if (!$this->runtime->start($claim, $partial, $final)) {
                return;
            }
            if (!$this->encode($claim, $partial, $stopRequested, $aacUsed)) {
                $this->runtime->defer($claim);
                return;
            }
            $this->runtime->withOwnership($claim, function () use ($claim, $partial, $final): void {
                if (!rename($partial, $final)) {
                    throw new RuntimeException('Unable to publish the audio rendition.');
                }
                if (!$this->runtime->complete($claim)) {
                    throw new RuntimeException('Audio rendition ownership expired before completion.');
                }
            });
        } catch (UnidentifiedSourceCodecException $refusal) {
            $this->runtime->refuse($claim, $refusal->getMessage());
            $this->logger->warning('Audio rendition refused: {reason}', ['reason' => $refusal->getMessage(), 'rendition' => $claim->runtime->key]);
        } catch (NativeExecutionException $error) {
            if ($error->uncertain) {
                throw $error;
            }
            $this->runtime->fail($claim, $error->getMessage(), $aacUsed);
            $this->logger->error('Audio rendition native execution rejected: {reason}', ['reason' => $error->getMessage()]);
        } catch (Throwable $error) {
            $this->runtime->fail($claim, $error->getMessage(), $aacUsed);
            $this->logger->error('Audio rendition worker failed: {reason}', ['reason' => $error->getMessage(), 'rendition' => $claim->runtime->key]);
        } finally {
            // A stale worker can clean only its own generation's incomplete file.
            if (is_file($partial)) {
                @unlink($partial);
            }
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * @param callable(): bool $stopRequested
     * @param-out AacImplementation|null $aacUsed the implementation the encode runs AAC through, so a failure can record it
     */
    private function encode(AudioRenditionClaim $claim, string $partial, callable $stopRequested, ?AacImplementation &$aacUsed): bool
    {
        $input = $claim->runtime->input;
        if ($input->mode === 'copy' && !$this->verifyCopySource($claim, $stopRequested)) {
            return false;
        }
        $decoder = [];
        $implementation = null;
        if ($input->mode !== 'copy') {
            // The AAC implementation setting selects the encoder of AAC renditions
            // and the decoder of AAC sources; the source codec comes from a probe,
            // and only an AAC source gets the decoder forced on its first stream.
            $implementation = AacImplementation::from((string) $this->settings->get(TranscodeSettingDefinitions::AAC_IMPLEMENTATION));
            $sourceCodec = $this->identifySourceAudioCodec($claim, $stopRequested);
            if ($sourceCodec === false) {
                return false;
            }
            if ($sourceCodec === 'aac') {
                $decoder = ['-c:a:0', $implementation->decoderName()];
            }
            if ($input->format === AudioRenditionFormat::Aac || $sourceCodec === 'aac') {
                $aacUsed = $implementation;
                $this->aacProbe->assertAvailable($implementation);
            }
        }
        $arguments = [
            $this->ffmpegPath, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-threads', '1', '-filter_threads', '1', '-filter_complex_threads', '1', ...$decoder,
            ...FFmpegArguments::inputClause($input->sourcePath, FFmpegInputKind::LibraryAudio),
        ];
        if ($input->mode === 'copy') {
            array_push($arguments, '-map', '0:' . $input->streamIndex, '-c:a', 'copy', '-vn', '-sn', '-dn', '-movflags', '+faststart', '-f', 'mp4', $partial);
        } else {
            $arguments = [...$arguments, '-map', '0:a:0', ...self::codecArguments($input->format, $implementation), '-threads', '1', '-b:a', (string) $input->bitrate, $partial];
        }
        $result = $this->execute($claim, $arguments, self::TIMEOUT_SECONDS, $stopRequested);
        if ($result === null) {
            return false;
        }
        clearstatcache(true, $partial);
        if ($result['code'] !== 0 || !is_file($partial) || filesize($partial) === 0) {
            throw new RuntimeException(sprintf('Audio process exited with code %d: %s', $result['code'], substr(trim($result['error']), -2000)));
        }
        return true;
    }

    /**
     * The codec of the first audio stream, or false when the attempt was stopped. A probe that
     * names no codec runs once more; when the second names none either, the rendition is refused
     * rather than decoded by a decoder the AAC implementation setting did not select.
     *
     * @param callable(): bool $stopRequested
     * @throws UnidentifiedSourceCodecException
     */
    private function identifySourceAudioCodec(AudioRenditionClaim $claim, callable $stopRequested): string|false
    {
        $first = $this->probeSourceAudioCodec($claim, $stopRequested);
        if (!is_array($first)) {
            return $first;
        }
        $second = $this->probeSourceAudioCodec($claim, $stopRequested);
        if (!is_array($second)) {
            return $second;
        }
        throw new UnidentifiedSourceCodecException(self::probeOutcome($first), self::probeOutcome($second));
    }

    /**
     * The codec of the first audio stream, false when the attempt was stopped, or the probe's
     * result when it names no codec.
     *
     * @param callable(): bool $stopRequested
     * @return string|false|array{code: int, output: string, error: string}
     */
    private function probeSourceAudioCodec(AudioRenditionClaim $claim, callable $stopRequested): string|false|array
    {
        $input = $claim->runtime->input;
        $probe = $this->execute($claim, [$this->ffprobePath, '-v', 'error', '-select_streams', 'a:0',
            '-show_entries', 'stream=codec_name', '-of', 'json', ...FFmpegArguments::inputClause($input->sourcePath, FFmpegInputKind::LibraryAudio)],
            self::PROBE_TIMEOUT_SECONDS, $stopRequested);
        if ($probe === null) {
            return false;
        }
        $data = $probe['code'] === 0 ? json_decode($probe['output'], true, 32) : null;
        $codec = is_array($data) ? ($data['streams'][0]['codec_name'] ?? null) : null;
        if (!is_string($codec)) {
            return $probe;
        }
        return $codec;
    }

    /** @param array{code: int, output: string, error: string} $probe */
    private static function probeOutcome(array $probe): string
    {
        return match (true) {
            str_contains($probe['error'], self::DEADLINE_EXCEEDED) => sprintf('timed out after %d seconds', self::PROBE_TIMEOUT_SECONDS),
            $probe['code'] !== 0 => sprintf('exited with code %d', $probe['code']),
            default => 'named no codec',
        };
    }

    /** @param callable(): bool $stopRequested */
    private function verifyCopySource(AudioRenditionClaim $claim, callable $stopRequested): bool
    {
        $input = $claim->runtime->input;
        $source = @fopen($input->sourcePath, 'rb');
        if ($source === false) {
            throw new RuntimeException('The admitted audio source cannot be read.');
        }
        $hash = hash_init('xxh3');
        $renewAt = 0.0;
        try {
            while (!feof($source)) {
                if ($stopRequested()) {
                    return false;
                }
                if (hrtime(true) >= $renewAt) {
                    if (!$this->runtime->renew($claim)) {
                        throw new RuntimeException('Audio rendition worker lost ownership.');
                    }
                    $renewAt = hrtime(true) + 1_000_000_000;
                }
                $chunk = fread($source, 1_048_576);
                if ($chunk === false) {
                    throw new RuntimeException('The admitted audio source cannot be read.');
                }
                hash_update($hash, $chunk);
            }
        } finally {
            fclose($source);
        }
        if (hash_final($hash) !== $input->sourceHash) {
            throw new RuntimeException('The admitted audio source changed before copying.');
        }
        $probe = $this->execute($claim, [$this->ffprobePath, '-v', 'error', '-select_streams', (string) $input->streamIndex,
            '-show_entries', 'stream=index,codec_type,codec_name', '-of', 'json',
            ...FFmpegArguments::inputClause($input->sourcePath, FFmpegInputKind::LibraryAudio)], 60, $stopRequested);
        if ($probe === null) {
            return false;
        }
        $data = $probe['code'] === 0 ? json_decode($probe['output'], true, 32, JSON_THROW_ON_ERROR) : null;
        $stream = is_array($data) ? ($data['streams'][0] ?? null) : null;
        if (!is_array($stream) || ($stream['index'] ?? null) !== $input->streamIndex
            || ($stream['codec_type'] ?? null) !== 'audio' || ($stream['codec_name'] ?? null) !== 'aac') {
            throw new RuntimeException('The selected source stream is not AAC audio.');
        }
        return true;
    }

    /**
     * @param list<string> $arguments
     * @param callable(): bool $stopRequested
     * @return array{code: int, output: string, error: string}|null
     */
    private function execute(AudioRenditionClaim $claim, array $arguments, int $timeout, callable $stopRequested): ?array
    {
        $renewAt = 0.0;
        $stopped = false;
        $result = ProcessExecutor::execNative($arguments, $timeout, function () use ($claim, $stopRequested, &$renewAt, &$stopped): bool {
            if ($stopRequested()) {
                $stopped = true;
                return false;
            }
            if (hrtime(true) >= $renewAt) {
                if (!$this->runtime->renew($claim)) {
                    throw new RuntimeException('Audio rendition worker lost ownership.');
                }
                $renewAt = hrtime(true) + 1_000_000_000;
            }
            return true;
        });
        return $stopped ? null : $result;
    }

    /** @return list<string> */
    private static function codecArguments(AudioRenditionFormat $format, AacImplementation $aacImplementation): array
    {
        return match ($format) {
            AudioRenditionFormat::Opus => ['-c:a', 'libopus', '-f', 'ogg'],
            AudioRenditionFormat::Aac => ['-c:a', $aacImplementation->encoderName(), '-f', 'adts'],
            AudioRenditionFormat::Mp3 => ['-c:a', 'libmp3lame', '-write_xing', '0', '-f', 'mp3'],
        };
    }
}
