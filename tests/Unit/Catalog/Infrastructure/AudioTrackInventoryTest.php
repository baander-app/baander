<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure;

use App\Catalog\Application\Port\VideoPlaybackInformationPort;
use App\Catalog\Infrastructure\AudioTrackInventory;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\TestCase;

final class AudioTrackInventoryTest extends TestCase
{
    public function testCommentaryComesFromStoredDispositionOrTitleFallback(): void
    {
        $information = $this->createStub(VideoPlaybackInformationPort::class);
        $information->method('information')->willReturn(['audioTracks' => [
            ['index' => 1, 'language' => 'eng', 'title' => 'English', 'codec' => 'aac', 'channels' => 2, 'isDefault' => true, 'isCommentary' => false],
            ['index' => 2, 'language' => 'eng', 'title' => 'Director Commentary', 'codec' => 'ac3', 'channels' => 2, 'isDefault' => false],
            ['index' => 3, 'language' => 'dan', 'title' => 'Danish', 'codec' => 'ac3', 'channels' => 6, 'isDefault' => false, 'disposition' => ['comment' => 1]],
        ]]);
        $tracks = (new AudioTrackInventory($information))->tracks(new PublicId(), LibraryReadScope::unrestricted());
        self::assertNotNull($tracks);
        self::assertSame(['a1', 'a2', 'a3'], array_column($tracks, 'key'));
        self::assertSame([false, true, true], array_column($tracks, 'isCommentary'));
    }

    public function testUnavailablePlaybackInformationHasNoInventory(): void
    {
        $information = $this->createStub(VideoPlaybackInformationPort::class);
        $information->method('information')->willReturn(null);
        self::assertNull((new AudioTrackInventory($information))->tracks(new PublicId(), LibraryReadScope::none()));
    }
}
