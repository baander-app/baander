<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Infrastructure;

use App\Party\Application\Exception\PartyMediaNotFoundException;
use App\Party\Infrastructure\PartyMediaAccess;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\PlaybackAccessInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The playback authority here knows two videos, one of them playable.
 */
final class PartyMediaAccessTest extends TestCase
{
    private Uuid $video;
    private Uuid $hiddenVideo;

    protected function setUp(): void
    {
        $this->video = Uuid::v7();
        $this->hiddenVideo = Uuid::v7();
    }

    public function testAPlayableVideoIsAccepted(): void
    {
        $this->expectNotToPerformAssertions();
        $this->access()->assertCanPlay($this->video);
    }

    public function testAMissingOrInaccessibleVideoIsNotFound(): void
    {
        $this->expectExceptionObject(PartyMediaNotFoundException::video());
        $this->access()->assertCanPlay($this->hiddenVideo);
    }

    private function access(): PartyMediaAccess
    {
        $playable = [$this->video->toString()];
        $playback = $this->createStub(PlaybackAccessInterface::class);
        $playback->method('assertAccess')->willReturnCallback(static function (Uuid $videoId) use ($playable): void {
            $videoIdString = $videoId->toString();
            if (!in_array(strtolower($videoIdString), $playable, true)) {
                throw new AccessDeniedException('Video is not accessible.');
            }
        });

        return new PartyMediaAccess($playback);
    }
}
