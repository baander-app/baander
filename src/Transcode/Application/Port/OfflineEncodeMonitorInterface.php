<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Transcode\Application\DTO\OfflineEncodeStage;

/** The download's side of an encode in progress: whether it goes on, its pin and its progress. */
interface OfflineEncodeMonitorInterface
{
    /**
     * Whether the encode goes on. It is asked before each step and every 50 ms while a command runs;
     * once it answers false the running command is stopped and the encode returns.
     *
     * @phpstan-impure
     */
    public function proceed(): bool;

    /** The encoder and FFmpeg build the encode uses, named before its first audio or video command. */
    public function encoderChosen(string $encoder, string $ffmpegBuild): void;

    /** The share of the stage done, in whole percent. */
    public function progress(OfflineEncodeStage $stage, int $percent): void;
}
