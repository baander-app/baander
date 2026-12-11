<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain\Model;

use App\Catalog\Domain\Model\DiscTitleBinding;
use App\Catalog\Domain\ValueObject\DiscSourceRevision;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DiscTitleBindingTest extends TestCase
{
    public function testABindingTakesTheComputedRevisionAndNamesItsSourceWithA128BitDigest(): void
    {
        $metadata = ['format' => 'dvd', 'titles' => [
            ['key' => 'dvd:title:1', 'number' => 1, 'duration' => 60.0, 'chapters' => []],
        ]];
        $binding = new DiscTitleBinding(Uuid::v7(), Uuid::v7(), DiscTitle::fromKey('dvd:title:1'), DiscSourceRevision::of($metadata));
        $metadata['titles'][0]['duration'] = 61.0;
        $revised = $binding->withRevision(DiscSourceRevision::of($metadata));

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $binding->sourceIdentity());
        self::assertNotSame($binding->sourceIdentity(), $revised->sourceIdentity());
    }

    public function testARevisionOfAnotherLengthIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DiscTitleBinding(Uuid::v7(), Uuid::v7(), DiscTitle::fromKey('dvd:title:1'), str_repeat('a', 64));
    }
}
