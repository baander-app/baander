<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\HardwareEncoder;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\Service\VideoProcessingRules;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Probes hardware only when explicitly called by the admitted worker runtime.
 *
 * Runs `ffmpeg -hwaccels` and `ffmpeg -encoders` to detect GPU capabilities,
 * then qualifies each detected accelerator's encoders in turn.
 * Produces an EncoderProfile for the best available hardware, or falls back to software.
 *
 * An encoder, hardware or software, qualifies when a test clip it encodes with the application's codec
 * flags, rate control and DASH muxing decodes back in software, without errors, to frames that match
 * the clip. A software encoder that fails stops startup; no other software encoder takes its place.
 *
 * Under native execution the deployment profile decides: a configured hardware encoder must qualify
 * on the configured device or startup fails, and without one the software encoder is qualified.
 *
 * A qualified hardware encoder then measures its largest frame, lying and upright, with one-frame trial
 * encodes, which the worker reports with its profile.
 */
class HardwareCapabilitiesProber
{
    /** The longest a one-frame trial encode may run before it counts as a refusal. */
    private const int TRIAL_TIMEOUT_SECONDS = 10;

    /** DCI 8K: a source frame between the 8K and 10K tiers that an encoder limited to 8192 columns takes. */
    private const array DCI_8K_FRAME = [8192, 4320];

    /** The qualification clip lasts one second at 30 frames per second, within one six-second segment. */
    private const int CLIP_RATE = 30;

    private const int CLIP_SECONDS = 1;

    private const int CLIP_FRAMES = self::CLIP_RATE * self::CLIP_SECONDS;

    /**
     * The lowest PSNR, in dB, at which a decoded clip frame still matches its source frame. On an AMD
     * RX 9070, intact encodes of the clip at the 360p tier's bitrate decoded to at least 38.9 dB per
     * frame with libx264, libx265, h264_vaapi and hevc_vaapi tagged hev1. hevc_vaapi tagged hvc1, whose
     * sample entry carries parameter sets other than those the slices were coded with, decoded to
     * 5.3 dB. The bound sits 14 dB below the first and 20 dB above the second.
     */
    private const float MINIMUM_PSNR = 25.0;

    /** The software encoders an encoder setting can name; any other setting encodes in software with libx265. */
    private const array SOFTWARE_ENCODERS = ['libx264', 'libx265', 'libsvtav1', 'libvvenc'];

    private ?EncoderProfile $profile = null;

    /**
     * @param string $qualificationDirectory where qualification clips are written and read back, on storage
     *        the execution worker shares; empty for the system temporary directory
     */
    public function __construct(
        private readonly MediaExecutionPolicy $executionPolicy,
        private readonly LoggerInterface $logger,
        private readonly string $ffmpegPath = '/usr/bin/ffmpeg',
        private readonly string $preferredEncoder = '',
        private readonly string $hwAccelDevice = '',
        private readonly float $bitrateMultiplier = 1.0,
        private readonly ?DeploymentProfile $deploymentProfile = null,
        private readonly string $qualificationDirectory = '',
    ) {
        // The worker builds the prober at start, so a bad multiplier stops it there instead of failing every encode.
        SegmentEncoder::assertBitrateMultiplier($bitrateMultiplier);
    }

    public function probeForWorker(): EncoderProfile
    {
        $this->executionPolicy->assertAllowed(MediaOperation::VideoEncode);

        return $this->profile ??= $this->qualify() |> $this->withMeasuredFrame(...);
    }

    private function qualify(): EncoderProfile
    {
        if (ProcessExecutor::usesNativeExecution()) {
            return $this->deploymentProfile?->hardware === null
                ? $this->qualifySoftware(self::softwareEncoder($this->preferredEncoder))
                : $this->qualifyConfiguredHardware($this->deploymentProfile->hardware);
        }
        return $this->probe();
    }

    /** The software encoder the encoder setting names, or libx265 for any other setting. */
    private static function softwareEncoder(string $preferredEncoder): string
    {
        return in_array($preferredEncoder, self::SOFTWARE_ENCODERS, true) ? $preferredEncoder : 'libx265';
    }

    /** @throws SoftwareEncoderUnavailable when the encoder fails its round trip */
    private function qualifySoftware(string $encoder): EncoderProfile
    {
        if (!$this->qualifies(HardwareAccelerator::None, $encoder)) {
            throw new SoftwareEncoderUnavailable($encoder, $this->lastDiagnostic);
        }

        return EncoderProfile::software($encoder);
    }

    /**
     * A hardware encoder's largest frame, and the largest upright one beyond it: a device may take more
     * lines than its widest frame has. The common frame stands when the first trial fails. Software
     * encoders keep their known limits unmeasured.
     */
    private function withMeasuredFrame(EncoderProfile $profile): EncoderProfile
    {
        if (!$profile->isHardware()) {
            return $profile;
        }
        $started = hrtime(true);
        $measured = $profile->withMaxFrame(...$this->largestOf($profile, self::trialFrames()) ?? EncoderProfile::COMMON_FRAME);
        $upright = $this->largestOf($profile, self::uprightTrialFrames($measured));
        if ($upright !== null) {
            $measured = $measured->withMaxUprightFrame(...$upright);
        }
        $this->logger->info('Measured the hardware encoder\'s largest frame', [
            'encoder' => $profile->encoder,
            'maxFrame' => sprintf('%dx%d', ...$measured->maxFrame ?? EncoderProfile::COMMON_FRAME),
            'maxUprightFrame' => $upright === null ? null : sprintf('%dx%d', ...$upright),
            'seconds' => self::secondsSince($started),
        ]);

        return $measured;
    }

    /**
     * Trial encodes run at the frames in ascending order and stop at the first refusal or timeout, since
     * a larger frame exceeds the limit that refused the smaller one.
     *
     * @param list<array{int, int}> $frames
     * @return array{int, int}|null the largest frame encoded, null when the first one failed
     */
    private function largestOf(EncoderProfile $profile, array $frames): ?array
    {
        $largest = null;
        foreach ($frames as $frame) {
            if (!$this->trialEncode($profile, $frame)) {
                break;
            }
            $largest = $frame;
        }

        return $largest;
    }

    /**
     * The ladder's tier frames larger than the common frame, and DCI 8K, by pixel count; widths and
     * heights both grow along the list.
     *
     * @return list<array{int, int}>
     */
    private static function trialFrames(): array
    {
        $frames = [self::DCI_8K_FRAME];
        foreach (QualityTier::ladder() as $tier) {
            if (!EncoderProfile::workerEncodes(null, $tier->width, $tier->height)) {
                $frames[] = [$tier->width, $tier->height];
            }
        }
        usort($frames, static fn(array $a, array $b): int => $a[0] * $a[1] <=> $b[0] * $b[1]);

        return $frames;
    }

    /**
     * The ladder's frames standing upright that the measured frame does not hold.
     *
     * @return list<array{int, int}>
     */
    private static function uprightTrialFrames(EncoderProfile $measured): array
    {
        $upright = array_map(static fn(QualityTier $tier): array => [$tier->height, $tier->width], QualityTier::ladder());

        return array_filter($upright, static fn(array $frame): bool => !$measured->encodesFrame(...$frame)) |> array_values(...);
    }

    /**
     * The configured accelerator's first encoder that qualifies on the configured device, in the order
     * candidates() gives.
     *
     * @throws HardwareEncoderUnavailable when none qualifies
     */
    private function qualifyConfiguredHardware(HardwareEncoder $hardware): EncoderProfile
    {
        $accelerator = HardwareAccelerator::from($hardware->accelerator);
        $device = $hardware->device ?? '';
        $rejections = [];
        foreach (self::candidates($accelerator, $this->preferredEncoder) as $encoder) {
            if ($this->qualifies($accelerator, $encoder, $device)) {
                $this->logger->info('Using configured hardware encoder', [
                    'encoder' => $encoder,
                    'accelerator' => $accelerator->value,
                    'device' => $device,
                    'rejected' => array_keys($rejections),
                ]);

                return EncoderProfile::fromEncoderName($encoder, $device);
            }
            $rejections[$encoder] = $encoder . ': ' . $this->lastDiagnostic;
        }

        throw new HardwareEncoderUnavailable((string) array_key_first($rejections), $device, implode('; ', $rejections));
    }

    /**
     * The accelerator's encoders in the order qualification tries them: the one the encoder setting
     * names, alone, or else HEVC and then H.264, so a device whose HEVC output does not decode still
     * encodes in hardware.
     *
     * @return non-empty-list<string>
     */
    private static function candidates(HardwareAccelerator $accelerator, string $preferredEncoder): array
    {
        $encoders = [$accelerator->hevcEncoder(), $accelerator->h264Encoder()];

        return in_array($preferredEncoder, $encoders, true) ? [$preferredEncoder] : $encoders;
    }

    public function getProfile(): EncoderProfile
    {
        return $this->profile ?? throw new RuntimeException('Worker hardware capabilities have not been probed');
    }

    public function getBitrateMultiplier(): float
    {
        return $this->bitrateMultiplier;
    }

    /**
     * Probe hardware capabilities and produce the resolved EncoderProfile: the hardware encoder the
     * encoder setting names, or libx265 when it fails; the software encoder the setting names; or,
     * without a setting, the first hardware encoder auto-detection qualifies, or libx265.
     */
    private function probe(): EncoderProfile
    {
        if ($this->preferredEncoder !== '' && $this->preferredEncoder !== 'auto') {
            $accel = HardwareAccelerator::fromEncoderName($this->preferredEncoder);
            if ($accel !== HardwareAccelerator::None) {
                $profile = EncoderProfile::fromEncoderName($this->preferredEncoder, $this->hwAccelDevice);
                if ($this->qualifies($accel, $profile->encoder)) {
                    $this->logger->info('Using configured hardware encoder', [
                        'encoder' => $profile->encoder,
                        'accelerator' => $accel->value,
                    ]);

                    return $profile;
                }
                $this->logger->warning('Configured encoder not available, falling back', [
                    'encoder' => $this->preferredEncoder,
                ]);

                return $this->qualifySoftware('libx265');
            }

            return $this->qualifySoftware(self::softwareEncoder($this->preferredEncoder));
        }

        // Auto-detect: probe available hwaccels
        $availableHwaccels = $this->probeHwaccels();
        $availableEncoders = $this->probeEncoders();

        // Priority order for auto-detection
        $accelerators = [
            HardwareAccelerator::Nvenc,
            HardwareAccelerator::Qsv,
            HardwareAccelerator::Vaapi,
            HardwareAccelerator::Amf,
            HardwareAccelerator::VideoToolbox,
        ];

        foreach ($accelerators as $accelerator) {
            if (!in_array($accelerator->ffmpegHwaccelMethod(), $availableHwaccels, true)) {
                continue;
            }
            foreach (self::candidates($accelerator, '') as $encoder) {
                if (!in_array($encoder, $availableEncoders, true) || !$this->qualifies($accelerator, $encoder)) {
                    continue;
                }
                $profile = EncoderProfile::fromEncoderName($encoder, $this->hwAccelDevice ?: $accelerator->defaultDevicePath());
                $this->logger->info('Auto-detected hardware encoder', [
                    'encoder' => $encoder,
                    'accelerator' => $accelerator->value,
                    'device' => $profile->hwaccelDevice,
                ]);

                return $profile;
            }
        }

        $this->logger->info('No hardware accelerator available, using software encoding');

        return $this->qualifySoftware('libx265');
    }

    /**
     * @return list<string>
     */
    private function probeHwaccels(): array
    {
        $output = $this->exec([$this->ffmpegPath, '-hwaccels']);

        $methods = [];
        foreach (explode("\n", $output) as $line) {
            $line = trim($line);
            if ($line === '' || str_contains($line, 'Hardware acceleration')) {
                continue;
            }
            $methods[] = $line;
        }

        $this->logger->debug('Detected hwaccel methods', ['methods' => $methods]);

        return $methods;
    }

    /**
     * @return list<string>
     */
    private function probeEncoders(): array
    {
        $output = $this->exec([$this->ffmpegPath, '-encoders']);

        $encoders = [];
        $hwPatterns = ['nvenc', 'vaapi', 'videotoolbox', '_qsv', '_amf'];
        foreach (explode("\n", $output) as $line) {
            foreach ($hwPatterns as $pattern) {
                if (str_contains($line, $pattern)) {
                    if (preg_match('/^\s*\S+\s+(\S+)\s+/', $line, $matches)) {
                        $encoders[] = $matches[1];
                    }
                }
            }
        }

        $this->logger->debug('Detected hardware encoders', ['encoders' => $encoders]);

        return $encoders;
    }

    /**
     * Whether the encoder qualifies by its round trip. A rejection is logged with its reason, which
     * lastDiagnostic keeps.
     */
    private function qualifies(HardwareAccelerator $accel, string $encoder, ?string $configuredDevice = null): bool
    {
        $started = hrtime(true);
        $qualified = $this->roundTrip($accel, $encoder, $configuredDevice);
        $context = ['encoder' => $encoder, 'seconds' => self::secondsSince($started)];
        if ($qualified) {
            $this->logger->info('Encoder qualified', $context);
        } else {
            $this->logger->warning('Encoder failed qualification', $context + ['reason' => $this->lastDiagnostic]);
        }

        return $qualified;
    }

    /**
     * Encodes the qualification clip as a stream encode does, with the encoder's codec flags, the 360p
     * tier's rate control and the DASH muxer writing fragmented MP4, then decodes the published
     * presentation in software beside the clip's own frames. Under an `hvc1` sample entry the MP4 muxer
     * drops the parameter sets from the slices and a decoder reads those of the sample entry, so an
     * encoder whose global header differs from its in-band headers decodes to wrong pictures, which an
     * encode to the null muxer cannot show. Neither can it show an encoder that refuses the stream's
     * rate control, as SVT-AV1 refuses a peak rate outside capped CRF.
     */
    private function roundTrip(HardwareAccelerator $accel, string $encoder, ?string $configuredDevice): bool
    {
        $directory = ($this->qualificationDirectory === '' ? sys_get_temp_dir() . '/baander-encoder-qualification' : $this->qualificationDirectory)
            . '/' . bin2hex(random_bytes(8));
        if (!@mkdir($directory, 0755, true) && !is_dir($directory)) {
            $this->lastDiagnostic = 'The qualification directory could not be created.';

            return false;
        }
        try {
            $output = $this->exec($this->clipEncode($accel, $encoder, $configuredDevice, $directory));
            if ($this->lastExitCode !== 0) {
                $this->lastDiagnostic = FFmpegLog::failureReason($output);

                return false;
            }
            $output = $this->exec($this->clipDecode($directory));
            if ($this->lastExitCode !== 0) {
                $this->lastDiagnostic = 'The clip did not decode: ' . FFmpegLog::failureReason($output);

                return false;
            }
            $mismatch = self::decodeMismatch($output);
            $this->lastDiagnostic = $mismatch ?? '';

            return $mismatch === null;
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
    }

    /** @return list<string> */
    private function clipEncode(HardwareAccelerator $accel, string $encoder, ?string $configuredDevice, string $directory): array
    {
        $tier = QualityTier::p360();
        $command = [$this->ffmpegPath, '-nostdin', '-y', '-hide_banner', '-loglevel', 'level+error',
            '-threads', '1', '-filter_threads', '1', '-filter_complex_threads', '1'];
        array_push($command, ...$this->deviceArguments($accel, $configuredDevice));
        array_push($command, ...FFmpegArguments::inputClause(self::clipSource(), FFmpegInputKind::GeneratedSource));
        if ($accel->requiresDevicePath()) {
            array_push($command, '-vf', 'format=nv12,hwupload');
        }
        array_push($command, ...FFmpegArguments::flags(VideoProcessingRules::codecFlags($encoder)));
        array_push($command, ...FFmpegArguments::flags(VideoProcessingRules::rateControlFlags($encoder, $tier)));
        array_push(
            $command,
            '-threads:v', '1',
            '-f', 'dash',
            '-seg_duration', '6',
            '-dash_segment_type', 'mp4',
            '-format_options', 'movflags=+negative_cts_offsets',
            '-init_seg_name', 'init-$RepresentationID$.mp4',
            '-media_seg_name', 'track-$RepresentationID$-seg-$Number%05d$.m4s',
            $directory . '/manifest.mpd',
        );

        return $command;
    }

    /**
     * Decodes the presentation in software and writes one PSNR line per frame pair to standard output,
     * with every error the decoder logs marked `[error]`.
     *
     * @return list<string>
     */
    private function clipDecode(string $directory): array
    {
        return [
            $this->ffmpegPath, '-nostdin', '-hide_banner', '-loglevel', 'level+error',
            '-threads', '1', '-filter_threads', '1', '-filter_complex_threads', '1',
            ...FFmpegArguments::inputClause($directory . '/manifest.mpd', FFmpegInputKind::PublishedPresentation),
            ...FFmpegArguments::inputClause(self::clipSource(), FFmpegInputKind::GeneratedSource),
            '-lavfi', '[0:v][1:v]psnr=shortest=1:stats_file=-',
            '-f', 'null', '-',
        ];
    }

    /**
     * The qualification clip at the 360p tier's frame, the smallest the ladder encodes: hardware
     * encoders have minimum sizes, and AMD's RDNA4 HEVC encoder refuses widths below 384.
     */
    private static function clipSource(): string
    {
        $tier = QualityTier::p360();

        return sprintf('testsrc2=s=%dx%d:r=%d:d=%d', $tier->width, $tier->height, self::CLIP_RATE, self::CLIP_SECONDS);
    }

    /**
     * What sets the decoded clip apart from its source, or null when every frame decoded without
     * errors at MINIMUM_PSNR or more.
     */
    private static function decodeMismatch(string $output): ?string
    {
        $errors = FFmpegLog::errorLines($output);
        $psnr = FFmpegLog::psnrFrames($output);
        $lowest = $psnr === [] ? null : min($psnr);
        $findings = [];
        if ($errors !== []) {
            $findings[] = sprintf('the decoder reported %d errors, first: %s', count($errors), trim((string) reset($errors)));
        }
        if (count($psnr) !== self::CLIP_FRAMES) {
            $findings[] = sprintf('%d of %d frames decoded', count($psnr), self::CLIP_FRAMES);
        }
        if ($lowest !== null && $lowest < self::MINIMUM_PSNR) {
            $findings[] = sprintf('the lowest frame PSNR against the source is %.1f dB, below %.0f dB', $lowest, self::MINIMUM_PSNR);
        }

        return $findings === [] ? null : 'The decoded clip does not match its source: ' . implode('; ', $findings) . '.';
    }

    /**
     * Whether the hardware encoder encodes one frame of the trial size to the null muxer on its device
     * within TRIAL_TIMEOUT_SECONDS. VAAPI, QSV and AMF encoders take the frame uploaded to the device.
     *
     * @param array{int, int} $frame
     */
    private function trialEncode(EncoderProfile $profile, array $frame): bool
    {
        $accel = $profile->accelerator;
        $command = [$this->ffmpegPath, '-nostdin', '-y', '-threads', '1', '-filter_threads', '1', '-filter_complex_threads', '1'];
        array_push($command, ...$this->deviceArguments($accel, $profile->hwaccelDevice));
        $testSource = sprintf('nullsrc=s=%dx%d:d=0.1', ...$frame);
        array_push($command, ...FFmpegArguments::inputClause($testSource, FFmpegInputKind::GeneratedSource));
        array_push($command, '-frames:v', '1');
        if ($accel->requiresDevicePath()) {
            array_push($command, '-vf', 'format=nv12,hwupload');
        }
        array_push($command, '-c:v', $profile->encoder, '-threads', '1', '-f', 'null', '-');
        $this->exec($command, self::TRIAL_TIMEOUT_SECONDS);
        if ($this->lastExitCode !== 0) {
            $this->logger->debug('Encoder trial encode failed', [
                'encoder' => $profile->encoder,
                'frame' => sprintf('%dx%d', ...$frame),
                'exitCode' => $this->lastExitCode,
            ]);

            return false;
        }

        return true;
    }

    /**
     * The device a VAAPI, QSV or AMF encoder opens: the configured one, else the prober's, else the
     * accelerator's default.
     *
     * @return list<string>
     */
    private function deviceArguments(HardwareAccelerator $accel, ?string $configuredDevice): array
    {
        if (!$accel->requiresDevicePath()) {
            return [];
        }
        $device = $configuredDevice ?: ($this->hwAccelDevice ?: $accel->defaultDevicePath());
        $method = $accel->ffmpegHwaccelMethod();

        return ['-init_hw_device', sprintf('%s=%s_0:%s', $method, $method, $device)];
    }

    private static function secondsSince(int|float $started): float
    {
        return round((hrtime(true) - $started) / 1e9, 2);
    }

    protected int $lastExitCode = 0;

    /** Why the most recent qualification or test encode failed, for a startup failure reason. */
    private string $lastDiagnostic = '';

    /**
     * Runs the command and records its exit status; a command still running at the timeout is killed,
     * records -1 and ends its output with the timeout, as native execution ends it with its deadline.
     *
     * @param list<string> $command
     * @phpstan-impure
     */
    protected function exec(array $command, int $timeoutSeconds = 30): string
    {
        if (ProcessExecutor::usesNativeExecution()) {
            $result = ProcessExecutor::exec($command, $timeoutSeconds);
            $this->lastExitCode = $result['code'];
            return $result['output'] . $result['error'];
        }
        $output = tmpfile();
        if ($output === false) {
            throw new RuntimeException('Cannot create hardware probe output stream');
        }
        try {
            $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output];
            $process = proc_open($command, $descriptors, $pipes, env_vars: array_replace(getenv(), ['OMP_NUM_THREADS' => '1', 'OPENBLAS_NUM_THREADS' => '1']));
            if ($process === false) {
                throw new RuntimeException(sprintf('Failed to execute: %s', $command[0]));
            }
            $deadline = hrtime(true) + $timeoutSeconds * 1_000_000_000;
            while (($status = proc_get_status($process))['running'] && hrtime(true) < $deadline) {
                usleep(20_000);
            }
            if ($status['running']) {
                proc_terminate($process, 9);
            }
            proc_close($process);
            // proc_get_status() reports the exit code once; proc_close() after it cannot.
            $this->lastExitCode = $status['running'] ? -1 : $status['exitcode'];
            rewind($output);
            $stdout = (string) stream_get_contents($output);

            return $status['running'] ? $stdout . sprintf("The command did not finish within %d seconds.\n", $timeoutSeconds) : $stdout;
        } finally {
            fclose($output);
        }
    }
}
