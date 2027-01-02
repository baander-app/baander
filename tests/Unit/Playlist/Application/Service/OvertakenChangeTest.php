<?php

declare(strict_types=1);

namespace App\Tests\Unit\Playlist\Application\Service;

use App\Playlist\Application\Exception\PlaylistWriteConflictException;
use App\Playlist\Application\Service\OvertakenChange;
use App\Shared\Application\Exception\NotFoundException;
use PHPUnit\Framework\TestCase;

final class OvertakenChangeTest extends TestCase
{
    public function testAChangeIsAppliedUntilNoOtherWriterOvertakesIt(): void
    {
        $attempts = 0;

        $answer = OvertakenChange::repeat(static function () use (&$attempts): string {
            if (++$attempts < 5) {
                throw new PlaylistWriteConflictException();
            }

            return 'saved';
        });

        self::assertSame(['saved', 5], [$answer, $attempts]);
    }

    public function testTheConflictOfTheLastAttemptIsTheAnswer(): void
    {
        $attempts = 0;
        $this->expectException(PlaylistWriteConflictException::class);
        try {
            OvertakenChange::repeat(static function () use (&$attempts): never {
                ++$attempts;
                throw new PlaylistWriteConflictException();
            });
        } finally {
            self::assertSame(5, $attempts);
        }
    }

    public function testARefusalIsNotRepeated(): void
    {
        $attempts = 0;
        $this->expectException(NotFoundException::class);
        try {
            OvertakenChange::repeat(static function () use (&$attempts): never {
                ++$attempts;
                throw new NotFoundException('Playlist not found.');
            });
        } finally {
            self::assertSame(1, $attempts);
        }
    }
}
