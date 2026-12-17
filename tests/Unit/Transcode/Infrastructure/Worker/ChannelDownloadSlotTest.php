<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Download\Application\Port\DownloadYieldReason;
use App\Transcode\Infrastructure\Worker\ChannelDownloadSlot;
use PHPUnit\Framework\TestCase;

final class ChannelDownloadSlotTest extends TestCase
{
    /** @var resource */
    private $runner;
    private ChannelDownloadSlot $slot;

    protected function setUp(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$this->runner, $child] = $pair;
        $this->slot = new ChannelDownloadSlot($child);
    }

    public function testTheChildKeepsItsSlotUntilTheRunnerSaysYieldAndThenKeepsTheReason(): void
    {
        self::assertNull($this->slot->yieldReason());
        fwrite($this->runner, 'yield live_');
        self::assertNull($this->slot->yieldReason(), 'A partial line is not a yield yet.');
        fwrite($this->runner, "playback\n");

        self::assertSame(DownloadYieldReason::LivePlayback, $this->slot->yieldReason());
        fwrite($this->runner, "yield estimate\n");
        self::assertSame(DownloadYieldReason::LivePlayback, $this->slot->yieldReason(), 'The first reason stands.');
    }

    public function testAnEstimateYieldNamesTheEstimate(): void
    {
        fwrite($this->runner, "yield estimate\n");

        self::assertSame(DownloadYieldReason::Estimate, $this->slot->yieldReason());
    }

    public function testTheChildHoldsItsWorkFromAHoldLineUntilTheRelease(): void
    {
        self::assertFalse($this->slot->held());
        fwrite($this->runner, "hold\n");
        self::assertTrue($this->slot->held());
        self::assertNull($this->slot->yieldReason(), 'A hold keeps the slot.');
        fwrite($this->runner, "release\n");

        self::assertFalse($this->slot->held());
    }

    public function testAHoldWithoutAReleaseEndsAtItsBoundAndEachHoldLineRenewsIt(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        $slot = new ChannelDownloadSlot($pair[1], holdSeconds: 0.3);

        fwrite($pair[0], "hold\n");
        self::assertTrue($slot->held());
        usleep(200_000);
        fwrite($pair[0], "hold\n");
        self::assertTrue($slot->held());
        usleep(200_000);
        self::assertTrue($slot->held(), 'The second hold line renewed the bound.');
        usleep(150_000);

        self::assertFalse($slot->held(), 'No release came, and the bound passed.');
    }

    public function testLinesReadTogetherApplyInOrderAndAYieldDuringAHoldStillYields(): void
    {
        fwrite($this->runner, "hold\nrelease\nhold\nyield live_playback\n");

        self::assertTrue($this->slot->held());
        self::assertSame(DownloadYieldReason::LivePlayback, $this->slot->yieldReason());
    }

    public function testAClosedChannelLosesTheSlot(): void
    {
        fclose($this->runner);

        $this->expectExceptionMessage('slot channel to the media worker closed');
        $this->slot->yieldReason();
    }

    public function testALineOutsideTheGrammarLosesTheSlot(): void
    {
        fwrite($this->runner, "slot media-video-0 2\n");

        $this->expectExceptionMessage('malformed');
        $this->slot->yieldReason();
    }
}
