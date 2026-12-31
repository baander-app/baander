<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application\Service;

use App\Shared\Application\Service\WorkRounds;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class WorkRoundsTest extends TestCase
{
    public function testEachWorkHasOneRoundAtATime(): void
    {
        $rounds = new WorkRounds(new ArrayAdapter());

        $round = $rounds->start('one');

        self::assertNotNull($round);
        self::assertNull($rounds->start('one'));
        self::assertNotNull($rounds->start('another'));
        self::assertTrue($rounds->isRunning('one'));
        $rounds->end('one', 'a round before');
        self::assertTrue($rounds->hold('one', $round));
        $rounds->end('one', $round);
        self::assertFalse($rounds->isRunning('one'));
    }

    public function testARoundWhoseEntryWasLostGoesOnAndOneThatWasReplacedEnds(): void
    {
        $cache = new ArrayAdapter();
        $rounds = new WorkRounds($cache);
        $round = $rounds->start('one') ?? '';
        $cache->clear();

        self::assertTrue($rounds->hold('one', $round));

        $cache->clear();
        $rounds->start('one');
        self::assertFalse($rounds->hold('one', $round));
    }
}
