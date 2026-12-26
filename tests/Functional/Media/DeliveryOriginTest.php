<?php

declare(strict_types=1);

namespace App\Tests\Functional\Media;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Application\Http\PublicOrigins;
use App\Tests\Functional\Party\PartyPlayableMedia;
use App\Tests\Functional\TestCase;

/**
 * A client that reaches the server at one of its listed addresses gets media links at that address
 * and can play them; `.env.test` lists `https://baander.app`. Any other Host gets the public URL.
 */
final class DeliveryOriginTest extends TestCase
{
    use PartyPlayableMedia;

    private const string LISTED = 'https://baander.app';

    protected function tearDown(): void
    {
        $this->removePlayableMedia();
        parent::tearDown();
    }

    public function testASongAskedForAtAListedAddressPlaysAtThatAddress(): void
    {
        $music = $this->mediaLibrary('music');
        [, [$song]] = $this->playableAlbum($music, ['Opening']);
        $member = $this->memberOf($music);
        $delivery = ['kind' => 'track', 'id' => $song->getPublicId()->toString(), 'containers' => ['flac'], 'audioCodecs' => ['flac']];
        self::assertNotSame(self::LISTED, $this->publicOrigin());

        $url = $this->urlOf('POST', self::LISTED . '/api/stream/delivery', $member, $delivery);
        $unlisted = $this->urlOf('POST', 'https://unlisted.baander.app/api/stream/delivery', $member, $delivery);
        $this->client->request('GET', $url, [], [], ['HTTP_RANGE' => 'bytes=0-3']);

        self::assertStringStartsWith(self::LISTED . '/api/stream/original/track?', $url);
        self::assertSame(206, $this->client->getResponse()->getStatusCode());
        self::assertStringStartsWith($this->publicOrigin() . '/api/stream/original/track?', $unlisted);
    }

    public function testASubtitleAskedForAtAListedAddressStaysThere(): void
    {
        $movies = $this->mediaLibrary('movie');
        $video = $this->playableVideo($movies);
        $member = $this->memberOf($movies);
        $path = '/api/videos/' . $video->getPublicId()->toString() . '/subtitle-assets/s2';

        self::assertStringStartsWith(self::LISTED . $path . '?', $this->urlOf('POST', self::LISTED . $path . '/sign', $member));
        self::assertStringStartsWith($this->publicOrigin() . $path . '?', $this->urlOf('POST', 'https://unlisted.baander.app' . $path . '/sign', $member));
    }

    private function memberOf(LibraryEntity $library): User
    {
        $member = $this->createTestUser();
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $library->getId());

        return $member;
    }

    private function publicOrigin(): string
    {
        return self::getContainer()->get(PublicOrigins::class)->primary;
    }

    /** @param array<string, mixed> $content */
    private function urlOf(string $method, string $uri, User $member, array $content = []): string
    {
        return $this->assertJsonResponse($this->authenticatedRequest($method, $uri, $member, $content), 200, 'url')['url'];
    }
}
