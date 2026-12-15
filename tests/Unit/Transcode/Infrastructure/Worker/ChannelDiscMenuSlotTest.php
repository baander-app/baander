<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Transcode\Infrastructure\DiscMenu\DiscMenuFailure;
use App\Transcode\Infrastructure\Worker\ChannelDiscMenuSlot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChannelDiscMenuSlotTest extends TestCase
{
    /** @var resource */
    private $runner;

    /** @var resource */
    private $child;

    /** @var list<array{string, int}> */
    private array $adopted = [];

    protected function setUp(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$this->runner, $this->child] = $pair;
        stream_set_blocking($this->runner, false);
    }

    protected function tearDown(): void
    {
        foreach ([$this->runner, $this->child] as $end) {
            if (is_resource($end)) {
                fclose($end);
            }
        }
    }

    public function testAParkedSlotAsksOnceAndAdoptsTheGrantedSlot(): void
    {
        $slot = $this->slot();

        self::assertTrue($slot->held());
        $slot->release();
        $slot->release();
        self::assertFalse($slot->held(), 'A parked slot that asked for nothing waits for nothing.');
        $slot->request();
        $slot->request();
        self::assertFalse($slot->held());
        self::assertSame("park\nresume\n", $this->said());

        fwrite($this->runner, "slot media-video-1 7\n");

        self::assertTrue($slot->held());
        self::assertSame([['media-video-1', 7]], $this->adopted);
        $slot->request();
        self::assertSame('', $this->said(), 'A held slot asks for nothing.');
    }

    public function testAGrantSplitAcrossReadsIsTakenWhenComplete(): void
    {
        $slot = $this->slot();
        $slot->release();
        $slot->request();

        fwrite($this->runner, 'slot media-vid');
        self::assertFalse($slot->held());
        fwrite($this->runner, "eo-0 2\n");

        self::assertTrue($slot->held());
        self::assertSame([['media-video-0', 2]], $this->adopted);
    }

    /** @return iterable<string, array{bool}> */
    public static function parkedSlots(): iterable
    {
        yield 'parked' => [false];
        // The runner ends the session before it reads the request.
        yield 'asking for a slot' => [true];
    }

    #[DataProvider('parkedSlots')]
    public function testAParkedSlotThatTheRunnerEndsFailsTheSessionWithItsOwnMessage(bool $asked): void
    {
        $slot = $this->slot();
        $slot->release();
        if ($asked) {
            $slot->request();
        }
        self::assertFalse($slot->held());

        fwrite($this->runner, "end\n");

        try {
            $slot->held();
            self::fail('The parked session went on after the runner ended it.');
        } catch (DiscMenuFailure $failure) {
            self::assertSame(ChannelDiscMenuSlot::ENDED, $failure->getMessage());
            self::assertStringContainsString('parked', $failure->diagnostics);
        }
        self::assertSame([], $this->adopted);
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function brokenParkedChannels(): iterable
    {
        yield 'runner gone' => ['', true, 'closed'];
        yield 'grant nobody asked for' => ["slot media-video-0 3\n", false, 'malformed'];
    }

    #[DataProvider('brokenParkedChannels')]
    public function testAParkedSlotHearsABrokenChannelWithoutAskingForASlot(string $line, bool $close, string $diagnostics): void
    {
        $slot = $this->slot();
        $slot->release();
        fwrite($this->runner, $line);
        if ($close) {
            fclose($this->runner);
        }

        try {
            $slot->held();
            self::fail('The broken channel went unnoticed while parked.');
        } catch (DiscMenuFailure $failure) {
            self::assertSame('The disc menu lost its media slot.', $failure->getMessage());
            self::assertStringContainsString($diagnostics, $failure->diagnostics);
        }
        self::assertSame([], $this->adopted);
    }

    #[DataProvider('brokenChannels')]
    public function testABrokenChannelFailsTheSession(string $grant, bool $close, string $diagnostics): void
    {
        $slot = $this->slot();
        $slot->release();
        $slot->request();
        fwrite($this->runner, $grant);
        if ($close) {
            fclose($this->runner);
        }

        try {
            $slot->held();
            self::fail('The broken channel was taken for a slot.');
        } catch (DiscMenuFailure $failure) {
            self::assertSame('The disc menu lost its media slot.', $failure->getMessage());
            self::assertStringContainsString($diagnostics, $failure->diagnostics);
        }
        self::assertSame([], $this->adopted);
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function brokenChannels(): iterable
    {
        yield 'runner gone' => ['', true, 'closed'];
        yield 'malformed grant' => ["slot media-video-0 0\n", false, 'malformed'];
        yield 'grant of another kind' => ["grant media-video-0 3\n", false, 'malformed'];
        yield 'overlong grant' => [str_repeat('x', 300), false, 'overlong'];
    }

    private function slot(): ChannelDiscMenuSlot
    {
        return new ChannelDiscMenuSlot($this->child, function (string $client, int $generation): void {
            $this->adopted[] = [$client, $generation];
        });
    }

    private function said(): string
    {
        return (string) fread($this->runner, 1024);
    }
}
