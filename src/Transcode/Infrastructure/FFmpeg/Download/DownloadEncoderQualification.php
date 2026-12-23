<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use App\Transcode\Infrastructure\FFmpeg\FFmpegLog;
use App\Transcode\Infrastructure\FFmpeg\LocalProcessTimeoutException;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use JsonException;
use Psr\Log\LoggerInterface;

/**
 * Qualifies the encoders a media worker offers for downloads: libx264, libx265, libsvtav1 and
 * libvvenc, and the configured hardware family's H.264, HEVC and AV1 encoders.
 *
 * A download encodes its video in chunks and joins them with the concat demuxer into one MP4, whose
 * sample entry carries the first chunk's global header. An encoder qualifies at a bit depth under a
 * rate control when two consecutive one-second chunks of a generated source carry the same global
 * header as the file they join into, and that file decodes in software, without errors, to frames
 * that match the source. In the bitrate modes the second chunk takes twice the first chunk's rate, as
 * the chunks of one download take different rates. H.264 is checked at 8 bits, HEVC and AV1 at 8
 * and 10 bits, and VVC at 10 bits, the depths a download writes them at. A quality control must also
 * follow its value: a driver can accept a control and encode every value alike. A rate mode an
 * encoder fails at a bit depth is left out, with the reason logged.
 *
 * libplacebo is then checked on each Vulkan device the worker has: lavapipe, and on a VAAPI worker
 * the GPU's Vulkan device derived from its VAAPI device. A device qualifies when it reshapes the
 * image's Dolby Vision profile 5 known-answer clip within KNOWN_ANSWER_PSNR of the picture the clip
 * was made from. Its output is then encoded by each qualified encoder it can feed, at each of the
 * encoder's bit depths: BT.2020 PQ at 10 bits, tone-mapped BT.709 at 8. lavapipe feeds the software
 * encoders, a GPU also the VAAPI encoders on its node. A device that feeds none is left out.
 *
 * The result is cached in the qualification directory under a digest of the FFmpeg binary, the VAAPI
 * driver, the clips and every command the checks run, so a worker start with the same build, device
 * and checks reads it instead of encoding again. A result is not cached when a check ended without a
 * verdict: past its deadline, by a signal, or without room to write its files.
 */
class DownloadEncoderQualification
{
    private const int TIMEOUT_SECONDS = 30;

    /** The 360p tier's frame: hardware encoders have minimum sizes, and AMD's RDNA4 HEVC encoder refuses widths below 384. */
    private const string FRAME = '640x360';

    private const int FRAME_RATE = 30;

    private const int CHUNK_FRAMES = self::FRAME_RATE;

    /**
     * The two chunks' rates in the bitrate modes, in bits per second. x264 and x265 derive the level
     * they write into the global header from the peak rate, so both peaks stay within one level.
     */
    private const array CHUNK_BITRATES = [500_000, 1_000_000];

    private const int QUALITY_PEAK_BITRATE = self::CHUNK_BITRATES[1];

    /** The quality mode's constant quality value for each software encoder: each encoder's documented default. */
    private const array CRF = ['libx264' => 23, 'libx265' => 28, 'libsvtav1' => 35, 'libvvenc' => 32];

    /** How much coarser a quality value the control is tried with, on FFmpeg's scale of about 51 values. */
    private const int COARSER_QUALITY = 20;

    /** The most of the first chunk's size its coarser encode may have; every software encoder writes less than a fifth. */
    private const float COARSER_SIZE = 0.75;

    /** The lowest PSNR, in dB, at which a decoded frame still matches its source frame; HardwareCapabilitiesProber explains the bound. */
    private const float MINIMUM_PSNR = 25.0;

    private const string CHUNK_LIST = "ffconcat version 1.0\nfile chunk-0.mp4\nfile chunk-1.mp4\n";

    /** The lowest PSNR, in dB, of a reshaped frame against its known answer; a frame the RPU does not reshape scores about 20. */
    private const float KNOWN_ANSWER_PSNR = 40.0;

    private const int CLIP_FRAMES = 8;

    /** Timestamps as frame numbers in one time base, so the PSNR filter pairs the clips' frames one to one. */
    private const string FRAME_NUMBERS = 'settb=1/25,setpts=N';

    private const string PROFILE_5_CLIP = 'profile5.mp4';

    private const string REFERENCE_CLIP = 'reference.mkv';

    /** Whether a check of this run ended without a verdict on its encoder or device. */
    private bool $interrupted = false;

    /**
     * @param string $qualificationDirectory where the checks write their files and the result is cached, on storage
     *        the execution worker shares; empty for the system temporary directory
     * @param string $dolbyVisionClips the directory of the image's Dolby Vision known-answer clips
     */
    public function __construct(
        private readonly DeploymentProfile $deploymentProfile,
        private readonly LoggerInterface $logger,
        private readonly string $ffmpegPath = '/usr/bin/ffmpeg',
        private readonly string $ffprobePath = '/usr/bin/ffprobe',
        private readonly string $qualificationDirectory = '',
        private readonly string $dolbyVisionClips = '/opt/baander/dolby-vision',
    ) {
    }

    /** The qualified encoders, or null when the FFmpeg binary cannot be read or the qualification directory cannot be created. */
    public function qualify(): ?QualifiedDownloadEncoders
    {
        $this->interrupted = false;
        $build = @hash_file('xxh128', $this->ffmpegPath);
        $directory = $this->directory();
        if ($build === false || (!@mkdir($directory, 0755, true) && !is_dir($directory))) {
            $this->logger->warning('Download encoders were not qualified: the FFmpeg binary or the qualification directory is unavailable', [
                'ffmpegPath' => $this->ffmpegPath,
                'directory' => $directory,
            ]);

            return null;
        }
        $driver = $this->vaapiDriver();
        $cache = sprintf('%s/download-%s.json', $directory, $this->cacheKey($build, $driver));
        $cached = self::readCache($cache);
        if ($cached !== null) {
            $this->logger->info('Read the qualified download encoders from the cache', ['encoders' => self::summary($cached)]);

            return $cached;
        }
        $started = hrtime(true);
        $encoders = $this->qualifyEncoders($directory, $driver);
        $result = new QualifiedDownloadEncoders($build, $encoders, $this->qualifyDevices($directory, $encoders));
        if ($this->interrupted) {
            $this->logger->warning('Download encoder checks ended without a verdict: the result is not cached, and the next start checks again');
        } else {
            $this->writeCache($cache, $result);
        }
        $this->logger->info('Qualified the download encoders', [
            'encoders' => self::summary($result),
            'seconds' => round((hrtime(true) - $started) / 1e9, 2),
        ]);

        return $result;
    }

    /**
     * Runs the command and returns its exit code and output; a command still running at the timeout
     * fails.
     *
     * @param list<string> $command
     * @return array{code: int, output: string, error: string}
     * @phpstan-impure
     */
    protected function exec(array $command): array
    {
        try {
            return ProcessExecutor::exec($command, self::TIMEOUT_SECONDS);
        } catch (LocalProcessTimeoutException $timeout) {
            return ['code' => -1, 'output' => '', 'error' => $timeout->getMessage()];
        }
    }

    /**
     * Runs a check's command and notes an end that says nothing about the encoder: the deadline's, a
     * signal's or a full disk's.
     *
     * @param list<string> $command
     * @return array{code: int, output: string, error: string}
     * @phpstan-impure
     */
    private function run(array $command): array
    {
        $result = $this->exec($command);
        ['code' => $code, 'error' => $error] = $result;
        // A command killed by a signal ends at 128 and the signal's number, or at -1 when it ran locally. FFmpeg
        // catches a stop signal and exits with 255; its own errors end at 1, at 8 or above 159.
        $signalled = $code === 255 || $code < 0 || ($code > 128 && $code < 160);
        $this->interrupted = $this->interrupted
            || $signalled
            || ProcessExecutor::reachedDeadline($error)
            || ($code !== 0 && str_contains($error, 'No space left on device'));

        return $result;
    }

    /** @return list<DownloadEncoder> */
    private function qualifyEncoders(string $directory, string $vaapiDriver): array
    {
        $encoders = [];
        foreach (self::candidates($this->accelerator()) as $encoder) {
            $controls = [];
            foreach (self::bitDepths($encoder) as $bitDepth) {
                $passes = fn (string $control): bool => $this->passes($encoder, $bitDepth, $control, $directory);
                $quality = array_find(self::qualityControls($encoder, $vaapiDriver), $passes);
                $bitrate = $passes('vbr') ? 'vbr' : null;
                $modes = [
                    DownloadRateMode::Quality->value => $quality,
                    DownloadRateMode::Bitrate->value => $bitrate,
                    DownloadRateMode::Size->value => $bitrate,
                ] |> array_filter(...);
                if ($modes !== []) {
                    $controls[$bitDepth] = $modes;
                }
            }
            if ($controls !== []) {
                $accelerator = HardwareAccelerator::fromEncoderName($encoder);
                $device = $accelerator->requiresDevicePath() ? $this->device() : '';
                $driver = $accelerator === HardwareAccelerator::None ? '' : DownloadEncoder::driverOf($vaapiDriver);
                $encoders[] = new DownloadEncoder($encoder, self::codec($encoder), $accelerator, $device, $controls, $driver);
            }
        }

        return $encoders;
    }

    /** The VAAPI device's driver and its version, as FFmpeg logs them; empty on a worker without one, or when it does not open. */
    private function vaapiDriver(): string
    {
        if ($this->accelerator() !== HardwareAccelerator::Vaapi) {
            return '';
        }
        $result = $this->run([
            $this->ffmpegPath, '-nostdin', '-hide_banner', '-nostats', '-v', 'verbose',
            ...$this->deviceArguments(HardwareAccelerator::Vaapi),
            ...FFmpegArguments::inputClause('nullsrc=size=64x64:rate=25:duration=0.04', FFmpegInputKind::GeneratedSource),
            '-f', 'null', '-',
        ]);

        return preg_match('/VAAPI driver: (.+)$/m', $result['error'], $line) === 1 ? $line[1] : '';
    }

    private function passes(string $encoder, int $bitDepth, string $control, string $directory): bool
    {
        $work = $directory . '/' . bin2hex(random_bytes(8));
        if (!@mkdir($work, 0755) || file_put_contents($work . '/chunks.ffconcat', self::CHUNK_LIST) === false) {
            $this->interrupted = true;

            return $this->rejects($encoder, $bitDepth, $control, 'The check directory could not be written.');
        }
        try {
            $commands = $this->commands($encoder, $bitDepth, $control, $work);
            foreach ([...$commands['encodes'], ...$commands['coarser'], $commands['join']] as $command) {
                $result = $this->run($command);
                if ($result['code'] !== 0) {
                    return $this->rejects($encoder, $bitDepth, $control, FFmpegLog::failureReason($result['error']));
                }
            }
            if ($commands['coarser'] !== []) {
                [$size, $coarser] = [(int) filesize($work . '/chunk-0.mp4'), (int) filesize($work . '/coarser.mp4')];
                if ($coarser > self::COARSER_SIZE * $size) {
                    return $this->rejects($encoder, $bitDepth, $control, sprintf('The control does not follow its quality value: %d bytes, and %d at a value %d coarser.', $size, $coarser, self::COARSER_QUALITY));
                }
            }
            $headers = array_map(fn (array $probe): string => trim($this->run($probe)['output']), $commands['probes']);
            if (in_array('', $headers, true) || count(array_unique($headers)) !== 1) {
                $listed = implode(', ', $headers);

                return $this->rejects($encoder, $bitDepth, $control, sprintf('The chunks and their join carry different global headers: %s.', $listed));
            }
            $decode = $this->run($commands['decode']);
            $mismatch = $decode['code'] === 0
                ? self::decodeMismatch($decode['output'] . $decode['error'])
                : 'The joined file did not decode: ' . FFmpegLog::failureReason($decode['error']);
            if ($mismatch !== null) {
                return $this->rejects($encoder, $bitDepth, $control, $mismatch);
            }

            return true;
        } finally {
            self::remove($work);
        }
    }

    /**
     * @param list<DownloadEncoder> $encoders
     * @return list<LibplaceboDevice>
     */
    private function qualifyDevices(string $directory, array $encoders): array
    {
        if (!is_file($this->clip(self::PROFILE_5_CLIP)) || !is_file($this->clip(self::REFERENCE_CLIP))) {
            $this->logger->warning('No Vulkan device was qualified: the Dolby Vision known-answer clips are missing', ['directory' => $this->dolbyVisionClips]);

            return [];
        }
        $devices = [];
        foreach ($this->vulkanDevices() as $vaapiDevice) {
            $name = $this->knownAnswer($vaapiDevice);
            if ($name === null) {
                continue;
            }
            $fed = [];
            foreach ($encoders as $encoder) {
                foreach (self::feedable($encoder, $vaapiDevice) ? array_keys($encoder->controls) : [] as $bitDepth) {
                    if ($this->feeds($encoder, $bitDepth, $vaapiDevice, $directory)) {
                        $fed[$encoder->encoder][] = $bitDepth;
                    }
                }
            }
            if ($fed === []) {
                $this->logger->warning('A Vulkan device fed no download encoder', ['device' => $name]);
                continue;
            }
            $devices[] = new LibplaceboDevice(LibplaceboDevice::driverOf($name), $name, $vaapiDevice, $fed);
        }

        return $devices;
    }

    /**
     * The device's name when libplacebo on it reshapes the profile 5 clip to its known answer; null
     * when it does not, with the reason logged.
     */
    private function knownAnswer(string $vaapiDevice): ?string
    {
        $result = $this->run($this->knownAnswerCommand($vaapiDevice));
        $output = $result['output'] . $result['error'];
        $psnr = FFmpegLog::psnrFrames($output);
        $name = preg_match('/Device \d+ selected: (.+) \([a-z ]+\) \(0x[0-9a-f]+\)$/m', $output, $selected) === 1 ? $selected[1] : null;
        $failure = match (true) {
            $result['code'] !== 0 => 'libplacebo failed: ' . FFmpegLog::failureReason($result['error']),
            $name === null => 'FFmpeg named no Vulkan device.',
            count($psnr) !== self::CLIP_FRAMES => sprintf('%d of %d frames were reshaped.', count($psnr), self::CLIP_FRAMES),
            min($psnr) < self::KNOWN_ANSWER_PSNR => sprintf('The reshaped clip misses its known answer: %.1f dB, below %.0f dB.', min($psnr), self::KNOWN_ANSWER_PSNR),
            default => null,
        };
        if ($failure !== null) {
            $this->logger->warning('A Vulkan device failed the libplacebo check', ['device' => $vaapiDevice === '' ? 'llvmpipe' : $vaapiDevice, 'reason' => $failure]);

            return null;
        }

        return $name;
    }

    /**
     * Whether the encoder, at the bit depth, encodes libplacebo's output on the device into a file
     * that carries the output's colours and decodes to its frames.
     */
    private function feeds(DownloadEncoder $encoder, int $bitDepth, string $vaapiDevice, string $directory): bool
    {
        $work = $directory . '/' . bin2hex(random_bytes(8));
        if (!@mkdir($work, 0755)) {
            $this->interrupted = true;

            return $this->rejects($encoder->encoder, $bitDepth, 'libplacebo', 'The check directory could not be written.');
        }
        try {
            $commands = $this->libplaceboCommands($encoder->encoder, $bitDepth, (string) array_first($encoder->controls[$bitDepth]), $vaapiDevice, $work);
            $encode = $this->run($commands['encode']);
            if ($encode['code'] !== 0) {
                return $this->rejects($encoder->encoder, $bitDepth, 'libplacebo', 'libplacebo\'s output did not encode: ' . FFmpegLog::failureReason($encode['error']));
            }
            $tags = trim($this->run($commands['probe'])['output']);
            $expected = $bitDepth === 10 ? 'smpte2084,bt2020' : 'bt709,bt709';
            if ($tags !== $expected) {
                return $this->rejects($encoder->encoder, $bitDepth, 'libplacebo', sprintf('libplacebo\'s output was encoded with the colours %s, not %s.', $tags, $expected));
            }
            $decode = $this->run($commands['decode']);
            $mismatch = $decode['code'] === 0
                ? self::decodeMismatch($decode['output'] . $decode['error'], self::CLIP_FRAMES)
                : 'The encoded file did not decode: ' . FFmpegLog::failureReason($decode['error']);

            return $mismatch === null || $this->rejects($encoder->encoder, $bitDepth, 'libplacebo', 'libplacebo\'s output, encoded: ' . $mismatch);
        } finally {
            self::remove($work);
        }
    }

    /** @return list<string> */
    private function knownAnswerCommand(string $vaapiDevice): array
    {
        return [
            $this->ffmpegPath, '-nostdin', '-hide_banner', '-nostats', '-v', 'verbose',
            ...LibplaceboChain::device($vaapiDevice),
            ...FFmpegArguments::inputClause($this->clip(self::PROFILE_5_CLIP), FFmpegInputKind::LibraryVideo),
            ...FFmpegArguments::inputClause($this->clip(self::REFERENCE_CLIP), FFmpegInputKind::LibraryVideo),
            '-lavfi', sprintf('[0:v]%s,%s[reshaped];[1:v]%2$s[reference];[reshaped][reference]psnr=shortest=1:stats_file=-', LibplaceboChain::filter(true, 'yuv420p10le'), self::FRAME_NUMBERS),
            '-f', 'null', '-',
        ];
    }

    /**
     * The commands of one encoder's libplacebo check: the encode of the profile 5 clip's reshaped
     * picture, the probe of its colours, and its decode beside the same picture.
     *
     * @return array{encode: list<string>, probe: list<string>, decode: list<string>}
     */
    private function libplaceboCommands(string $encoder, int $bitDepth, string $control, string $vaapiDevice, string $work): array
    {
        $vaapi = HardwareAccelerator::fromEncoderName($encoder) === HardwareAccelerator::Vaapi;
        $hdr = $bitDepth === 10;
        $format = $hdr ? 'yuv420p10le' : 'yuv420p';
        $output = $work . '/libplacebo.mp4';
        $clip = FFmpegArguments::inputClause($this->clip(self::PROFILE_5_CLIP), FFmpegInputKind::LibraryVideo);
        $filter = $vaapi
            ? LibplaceboChain::filter($hdr, $hdr ? 'p010' : 'nv12') . ',' . LibplaceboChain::VAAPI_UPLOAD
            : LibplaceboChain::filter($hdr, $format);

        return [
            'encode' => [
                $this->ffmpegPath, '-nostdin', '-y', '-hide_banner', '-loglevel', 'level+error',
                ...LibplaceboChain::device($vaapiDevice),
                ...$clip,
                '-vf', $filter,
                '-c:v', $encoder,
                ...self::encoderOptions($encoder),
                ...self::rateControl($encoder, $control, 0),
                '-an', '-f', 'mp4', $output,
            ],
            'probe' => [
                $this->ffprobePath, '-v', 'error', '-select_streams', 'v:0',
                '-show_entries', 'stream=color_transfer,color_primaries', '-of', 'csv=p=0',
                ...FFmpegArguments::inputClause($output, FFmpegInputKind::DownloadChunk),
            ],
            'decode' => [
                $this->ffmpegPath, '-nostdin', '-hide_banner', '-loglevel', 'level+error',
                ...LibplaceboChain::device($vaapiDevice),
                ...FFmpegArguments::inputClause($output, FFmpegInputKind::DownloadChunk),
                ...$clip,
                '-lavfi', sprintf('[1:v]%s,%s[source];[0:v]format=%s,%2$s[decoded];[decoded][source]psnr=shortest=1:stats_file=-', LibplaceboChain::filter($hdr, $format), self::FRAME_NUMBERS, $format),
                '-f', 'null', '-',
            ],
        ];
    }

    /**
     * The render nodes of the worker's Vulkan devices: empty for lavapipe, then the VAAPI device's
     * node on a VAAPI worker.
     *
     * @return non-empty-list<string>
     */
    private function vulkanDevices(): array
    {
        return $this->accelerator() === HardwareAccelerator::Vaapi ? ['', $this->device()] : [''];
    }

    /** lavapipe feeds the software encoders; a GPU also the VAAPI encoders on its own node. */
    private static function feedable(DownloadEncoder $encoder, string $vaapiDevice): bool
    {
        return $encoder->accelerator === HardwareAccelerator::None
            || ($encoder->accelerator === HardwareAccelerator::Vaapi && $vaapiDevice !== '' && $encoder->device === $vaapiDevice);
    }

    private function clip(string $name): string
    {
        return $this->dolbyVisionClips . '/' . $name;
    }

    private function rejects(string $encoder, int $bitDepth, string $control, string $reason): bool
    {
        $this->logger->warning('A download encoder check failed', [
            'encoder' => $encoder,
            'bitDepth' => $bitDepth,
            'control' => $control,
            'reason' => $reason,
        ]);

        return false;
    }

    /**
     * The commands of one check: the two chunk encodes, for a quality control the first chunk's
     * coarser encode, the chunks' join, the global header probes of both chunks and the join, and
     * the join's decode beside the source.
     *
     * @return array{encodes: list<list<string>>, coarser: list<list<string>>, join: list<string>, probes: list<list<string>>, decode: list<string>}
     */
    private function commands(string $encoder, int $bitDepth, string $control, string $work): array
    {
        $accelerator = HardwareAccelerator::fromEncoderName($encoder);
        $encode = fn (int $chunk, string $file, int $coarser = 0): array => [
            $this->ffmpegPath, '-nostdin', '-y', '-hide_banner', '-loglevel', 'level+error',
            ...$this->deviceArguments($accelerator),
            ...FFmpegArguments::inputClause(self::source($chunk, 1), FFmpegInputKind::GeneratedSource),
            ...self::pictureOptions($accelerator, $bitDepth),
            '-c:v', $encoder,
            ...self::encoderOptions($encoder),
            ...self::rateControl($encoder, $control, $chunk, $coarser),
            '-an', '-f', 'mp4', $work . '/' . $file,
        ];
        $probe = fn (string $file): array => [
            $this->ffprobePath, '-v', 'error', '-select_streams', 'v:0',
            '-show_entries', 'stream=extradata_hash', '-show_data_hash', 'SHA256',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            ...FFmpegArguments::inputClause($work . '/' . $file, FFmpegInputKind::DownloadChunk),
        ];

        return [
            'encodes' => [$encode(0, 'chunk-0.mp4'), $encode(1, 'chunk-1.mp4')],
            'coarser' => $control === 'vbr' ? [] : [$encode(0, 'coarser.mp4', self::COARSER_QUALITY)],
            'join' => [
                $this->ffmpegPath, '-nostdin', '-y', '-hide_banner', '-loglevel', 'level+error',
                ...FFmpegArguments::inputClause($work . '/chunks.ffconcat', FFmpegInputKind::DownloadChunkList),
                '-map', '0:v', '-c', 'copy', ...self::tag($encoder),
                '-f', 'mp4', $work . '/joined.mp4',
            ],
            'probes' => [$probe('chunk-0.mp4'), $probe('chunk-1.mp4'), $probe('joined.mp4')],
            'decode' => [
                $this->ffmpegPath, '-nostdin', '-hide_banner', '-loglevel', 'level+error',
                ...FFmpegArguments::inputClause($work . '/joined.mp4', FFmpegInputKind::DownloadChunk),
                ...FFmpegArguments::inputClause(self::source(0, 2), FFmpegInputKind::GeneratedSource),
                '-lavfi', '[0:v]format=yuv420p[decoded];[1:v]format=yuv420p[source];[decoded][source]psnr=shortest=1:stats_file=-',
                '-f', 'null', '-',
            ],
        ];
    }

    /**
     * The cache key: a digest of the FFmpeg build, of the VAAPI driver and of every command the checks
     * run, with the work directory left out.
     */
    private function cacheKey(string $build, string $vaapiDriver): string
    {
        $commands = [];
        foreach (self::candidates($this->accelerator()) as $encoder) {
            foreach (self::bitDepths($encoder) as $bitDepth) {
                foreach ([...self::qualityControls($encoder, $vaapiDriver), 'vbr'] as $control) {
                    $commands[] = $this->commands($encoder, $bitDepth, $control, '');
                    foreach ($this->vulkanDevices() as $vaapiDevice) {
                        $commands[] = $this->libplaceboCommands($encoder, $bitDepth, $control, $vaapiDevice, '');
                    }
                }
            }
        }
        foreach ($this->vulkanDevices() as $vaapiDevice) {
            $commands[] = $this->knownAnswerCommand($vaapiDevice);
        }
        $clips = array_map(fn (string $name): string|false => @hash_file('xxh128', $this->clip($name)), [self::PROFILE_5_CLIP, self::REFERENCE_CLIP]);

        $json = json_encode([$build, $vaapiDriver, $commands, $clips], JSON_THROW_ON_ERROR);

        return hash('xxh128', $json);
    }

    private static function readCache(string $path): ?QualifiedDownloadEncoders
    {
        $json = @file_get_contents($path);
        if ($json === false) {
            return null;
        }
        try {
            return json_decode($json, true, flags: JSON_THROW_ON_ERROR) |> QualifiedDownloadEncoders::fromArray(...);
        } catch (JsonException) {
            return null;
        }
    }

    private function writeCache(string $path, QualifiedDownloadEncoders $result): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $json = json_encode($result->jsonSerialize(), JSON_THROW_ON_ERROR);
        if (@file_put_contents($temporary, $json) === false || !@rename($temporary, $path)) {
            @unlink($temporary);
            $this->logger->warning('The qualified download encoders could not be cached', ['path' => $path]);
        }
    }

    private function directory(): string
    {
        return $this->qualificationDirectory === '' ? sys_get_temp_dir() . '/baander-encoder-qualification' : $this->qualificationDirectory;
    }

    private function accelerator(): HardwareAccelerator
    {
        $hardware = $this->deploymentProfile->hardware;

        return $hardware === null ? HardwareAccelerator::None : HardwareAccelerator::from($hardware->accelerator);
    }

    private function device(): string
    {
        return $this->deploymentProfile->hardware->device ?? $this->accelerator()->defaultDevicePath();
    }

    /** @return list<string> */
    private function deviceArguments(HardwareAccelerator $accelerator): array
    {
        if (!$accelerator->requiresDevicePath()) {
            return [];
        }
        $method = $accelerator->ffmpegHwaccelMethod();

        return ['-init_hw_device', sprintf('%s=%s_0:%s', $method, $method, $this->device())];
    }

    /** @return non-empty-list<string> the encoders to check, in the order downloads prefer them: hardware first */
    private static function candidates(HardwareAccelerator $accelerator): array
    {
        $software = ['libx264', 'libx265', 'libsvtav1', 'libvvenc'];
        $av1 = match ($accelerator) {
            HardwareAccelerator::Nvenc => ['av1_nvenc'],
            HardwareAccelerator::Vaapi => ['av1_vaapi'],
            HardwareAccelerator::Qsv => ['av1_qsv'],
            HardwareAccelerator::Amf => ['av1_amf'],
            HardwareAccelerator::None, HardwareAccelerator::VideoToolbox => [],
        };

        return $accelerator === HardwareAccelerator::None
            ? $software
            : [$accelerator->h264Encoder(), $accelerator->hevcEncoder(), ...$av1, ...$software];
    }

    private static function codec(string $encoder): string
    {
        return match (true) {
            str_contains($encoder, '264') => 'h264',
            str_contains($encoder, 'av1') => 'av1',
            str_contains($encoder, 'vvenc') => 'vvc',
            default => 'hevc',
        };
    }

    /** @return non-empty-list<int> */
    private static function bitDepths(string $encoder): array
    {
        return match (self::codec($encoder)) {
            'h264' => [8],
            'vvc' => [10],
            default => [8, 10],
        };
    }

    /**
     * The constant-quality controls the quality mode tries, in order. radeonsi has no ICQ, and in Mesa
     * 25.0.7 it accepts QVBR and ignores its value; its quality levels are constant QP, whatever a
     * later Mesa does with QVBR. Without a control the encoder has no quality mode.
     *
     * @return list<string>
     */
    private static function qualityControls(string $encoder, string $vaapiDriver): array
    {
        if (self::codec($encoder) === 'vvc') {
            return ['qp'];
        }

        return match (HardwareAccelerator::fromEncoderName($encoder)) {
            HardwareAccelerator::None => ['crf'],
            HardwareAccelerator::Nvenc => ['cq'],
            HardwareAccelerator::Qsv => ['icq'],
            HardwareAccelerator::Vaapi => DownloadEncoder::driverOf($vaapiDriver) === 'radeonsi' ? ['cqp'] : ['icq', 'qvbr', 'cqp'],
            HardwareAccelerator::Amf => ['qvbr'],
            HardwareAccelerator::VideoToolbox => [],
        };
    }

    /** A generated source: from its first second's start for the length in seconds. */
    private static function source(int $start, int $seconds): string
    {
        return sprintf(
            'testsrc2=s=%s:r=%d:d=2,trim=start=%d:duration=%d,setpts=PTS-STARTPTS',
            self::FRAME,
            self::FRAME_RATE,
            $start,
            $seconds,
        );
    }

    /**
     * The encoder's input frames: uploaded to the device for an encoder that opens one, otherwise in
     * the pixel format of the bit depth.
     *
     * @return list<string>
     */
    private static function pictureOptions(HardwareAccelerator $accelerator, int $bitDepth): array
    {
        if ($accelerator->requiresDevicePath()) {
            return ['-vf', ($bitDepth === 10 ? 'format=p010' : 'format=nv12') . ',hwupload'];
        }

        return ['-pix_fmt', match (true) {
            $bitDepth === 8 => 'yuv420p',
            $accelerator === HardwareAccelerator::None => 'yuv420p10le',
            default => 'p010le',
        }];
    }

    /**
     * libx265 writes its options, the rate among them, into an SEI message of its global header unless
     * `info` is off.
     *
     * @return list<string>
     */
    private static function encoderOptions(string $encoder): array
    {
        return [
            ...self::tag($encoder),
            ...($encoder === 'libx265' ? ['-x265-params', 'log-level=error:info=0'] : []),
            ...($encoder === 'libvvenc' ? ['-preset', 'faster', '-vvenc-params', DownloadCommandBuilder::VVENC_PARAMETERS] : []),
        ];
    }

    /**
     * HEVC is tagged `hvc1`, under which the MP4 muxer drops the parameter sets from the samples and a
     * decoder reads only those of the sample entry.
     *
     * @return list<string>
     */
    private static function tag(string $encoder): array
    {
        $tag = DownloadEncoder::sampleEntryTag(self::codec($encoder));

        return $tag === null ? [] : ['-tag:v', $tag];
    }

    /**
     * The rate control's options for one chunk. The bitrate control is one-pass VBR under a peak rate:
     * x264 and x265 with their VBV buffer, SVT-AV1 without a peak, which it refuses outside CRF, and
     * the hardware encoders with their look-ahead where they have one. $coarser raises a quality
     * control's value, on AV1's constant QP by the five steps of its quantizer index to a QP step.
     *
     * @return list<string>
     */
    private static function rateControl(string $encoder, string $control, int $chunk, int $coarser = 0): array
    {
        $accelerator = HardwareAccelerator::fromEncoderName($encoder);
        $peak = static fn (int $rate): array => ChunkRate::average(DownloadRateMode::Bitrate, $rate)->averageOptions();
        $rate = self::CHUNK_BITRATES[$chunk];

        return match ($control) {
            'crf' => ['-crf', (string) (self::CRF[$encoder] + $coarser)],
            'qp' => ['-qp', (string) (self::CRF[$encoder] + $coarser)],
            'cqp' => ['-rc_mode', 'CQP', '-global_quality', (string) ((25 + $coarser) * (self::codec($encoder) === 'av1' ? 5 : 1))],
            'cq' => ['-rc', 'vbr', '-cq', (string) (28 + $coarser), '-b:v', '0', '-rc-lookahead', '20'],
            'icq' => [...($accelerator === HardwareAccelerator::Vaapi ? ['-rc_mode', 'ICQ'] : []), '-global_quality', (string) (25 + $coarser)],
            'qvbr' => $accelerator === HardwareAccelerator::Vaapi
                ? ['-rc_mode', 'QVBR', '-global_quality', (string) (25 + $coarser), ...$peak(self::QUALITY_PEAK_BITRATE)]
                : ['-rc', 'qvbr', '-qvbr_quality_level', (string) (23 + $coarser), ...$peak(self::QUALITY_PEAK_BITRATE)],
            'vbr' => match ($accelerator) {
                HardwareAccelerator::None => $encoder === 'libsvtav1' ? ['-b:v', (string) $rate] : $peak($rate),
                HardwareAccelerator::Nvenc => ['-rc', 'vbr', ...$peak($rate), '-rc-lookahead', '20', '-multipass', 'fullres'],
                HardwareAccelerator::Qsv => [...$peak($rate), '-extbrc', '1', '-look_ahead_depth', '20'],
                HardwareAccelerator::Vaapi => ['-rc_mode', 'VBR', ...$peak($rate)],
                HardwareAccelerator::Amf => ['-rc', 'vbr_peak', ...$peak($rate), '-preanalysis', '1'],
                HardwareAccelerator::VideoToolbox => $peak($rate),
            },
            default => throw new \LogicException('Unknown download rate control ' . $control),
        };
    }

    /**
     * What sets a decoded file apart from its source, or null when all its frames decoded without
     * errors at MINIMUM_PSNR or more.
     */
    private static function decodeMismatch(string $output, int $frames = 2 * self::CHUNK_FRAMES): ?string
    {
        $errors = FFmpegLog::errorLines($output);
        $psnr = FFmpegLog::psnrFrames($output);
        $findings = [];
        if ($errors !== []) {
            $findings[] = sprintf('the decoder reported %d errors, first: %s', count($errors), trim((string) reset($errors)));
        }
        if (count($psnr) !== $frames) {
            $findings[] = sprintf('%d of %d frames decoded', count($psnr), $frames);
        }
        if ($psnr !== [] && min($psnr) < self::MINIMUM_PSNR) {
            $findings[] = sprintf('the lowest frame PSNR against the source is %.1f dB, below %.0f dB', min($psnr), self::MINIMUM_PSNR);
        }

        return $findings === [] ? null : 'The joined file does not match its source: ' . implode('; ', $findings) . '.';
    }

    /** Removes a check's directory with the files it wrote. */
    private static function remove(string $work): void
    {
        foreach (glob($work . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($work);
    }

    /** @return array<string, string> each encoder's bit depths and their rate modes, and each Vulkan device's encoders, for the log */
    private static function summary(QualifiedDownloadEncoders $result): array
    {
        $summary = [];
        foreach ($result->encoders as $encoder) {
            $depths = [];
            foreach ($encoder->controls as $bitDepth => $modes) {
                $names = implode(', ', array_keys($modes));
                $depths[] = sprintf('%d bits: %s', $bitDepth, $names);
            }
            $summary[$encoder->encoder] = implode('; ', $depths);
        }
        foreach ($result->libplacebo as $device) {
            $fed = array_map(static fn (string $encoder, array $bitDepths): string => sprintf('%s %s bits', $encoder, implode('/', $bitDepths)), array_keys($device->encoders), $device->encoders);
            $summary['libplacebo on ' . $device->name] = implode(', ', $fed);
        }

        return $summary;
    }
}
