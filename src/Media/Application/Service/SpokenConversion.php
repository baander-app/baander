<?php

declare(strict_types=1);

namespace App\Media\Application\Service;

use App\Media\Application\DTO\SpokenSource;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Exception\AudioRenditionFailedException;
use App\Transcode\Application\Port\AudioRendition;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;

/**
 * The conversions of the files of books and episodes: which there are, and at which bit rate. Only the negotiation
 * of a delivery asks for one, and every route that sends one looks for what the negotiation asked for.
 */
final readonly class SpokenConversion
{
    /**
     * The longest file that is converted, by format. The worker breaks a conversion off after an hour,
     * and the server of a household can be several times slower than the one that was measured.
     */
    private const array LONGEST_HOURS = ['opus' => 20, 'aac' => 10, 'mp3' => 10];

    /** In bits per second. Speech gains nothing from more, and a book of twenty hours takes 1.2 GB at it. */
    private const int BITRATE = 128_000;

    public function __construct(
        private AudioRenditionPortInterface $audio,
        private SystemSettingsPortInterface $settings,
    ) {}

    public function isInTime(SpokenSource $source, AudioRenditionFormat $format): bool
    {
        return $source->file->lengthMs <= self::LONGEST_HOURS[$format->value] * 3_600_000;
    }

    /**
     * Asks for the conversion of a file that is in time.
     *
     * @return ?AudioRendition null while it is queued or runs
     *
     * @throws AudioRenditionBusyException   when the member has as many unfinished ones as one may have
     * @throws AudioRenditionFailedException when it has failed
     */
    public function prepare(Uuid $member, SpokenSource $source, AudioRenditionFormat $format): ?AudioRendition
    {
        return $this->audio->prepare($member, $source->file->publicId->toString(), $source->path, $format, $this->bitrate(), $source->file->lengthMs);
    }

    /**
     * Waits for the conversion that the negotiation asked for.
     *
     * @return ?AudioRendition null when there is none, so that the client has to negotiate again
     *
     * @throws AudioRenditionBusyException   when no audio slot has taken it after the whole start wait
     * @throws AudioRenditionFailedException when it has failed
     */
    public function open(SpokenSource $source, AudioRenditionFormat $format): ?AudioRendition
    {
        return $this->isInTime($source, $format)
            ? $this->audio->openPrepared($source->file->publicId->toString(), $source->path, $format, $this->bitrate())
            : null;
    }

    private function bitrate(): int
    {
        return min(self::BITRATE, max(1, (int) $this->settings->get(TranscodeSettingDefinitions::MAX_BITRATE)) * 1000);
    }
}
