<?php

declare(strict_types=1);

namespace App\Tests\Unit\Session\Application\Service;

use App\Session\Application\Port\PlaybackOperation;
use App\Session\Application\Service\PlaybackRequestIdentity;
use PHPUnit\Framework\TestCase;

final class PlaybackRequestIdentityTest extends TestCase
{
    public function testRequestsWithIdenticalParametersMapToOneThirtyTwoHexIdentity(): void
    {
        $first = PlaybackRequestIdentity::digest(PlaybackOperation::Control, ['position' => 12.5, 'action' => 'seek', 'expectedRevision' => 3]);
        $second = PlaybackRequestIdentity::digest(PlaybackOperation::Control, ['action' => 'seek', 'expectedRevision' => 9, 'position' => 12.5]);

        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/D', $first);
        self::assertSame($first, $second);
        self::assertNotSame($first, PlaybackRequestIdentity::digest(PlaybackOperation::Control, ['action' => 'seek', 'position' => 13.5]));
    }
}
