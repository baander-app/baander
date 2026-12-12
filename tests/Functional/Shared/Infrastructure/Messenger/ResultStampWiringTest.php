<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\Infrastructure\Messenger;

use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieVideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Infrastructure\Messenger\Stamp\PartyMemberResultStamp;
use App\Tests\Functional\TestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The WebSocket party.join reads the joined membership from PartyMemberResultStamp, which only
 * the default bus's ResultStampMiddleware adds.
 */
final class ResultStampWiringTest extends TestCase
{
    public function testTheDefaultBusStampsTheJoinedPartyMember(): void
    {
        $host = $this->createTestUser();
        $library = new LibraryEntity(
            name: 'Result stamp test',
            slug: 'result-stamp-' . bin2hex(random_bytes(8)),
            path: '/media/result-stamp-' . bin2hex(random_bytes(8)),
            type: 'movie',
            filesystemType: 'local',
        );
        $video = new VideoEntity(new PublicId(), '/media/result-stamp.mkv', bin2hex(random_bytes(16)));
        $movie = new MovieEntity(new PublicId(), $library, 'Result stamp movie');
        $this->entityManager->persist($library);
        $this->entityManager->persist($video);
        $this->entityManager->persist($movie);
        $this->entityManager->persist(new MovieVideoEntity($movie, $video));
        $this->entityManager->flush();
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($host->getId(), $library->getId());
        $party = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', '/api/party/sessions/', $host, ['kind' => 'watch_party', 'item' => ['type' => 'video', 'id' => $video->getPublicId()->toString()]]),
            201,
            'data',
        )['data'];
        $session = self::getContainer()->get(PartySessionPortInterface::class)->findByPublicId(PublicId::fromString($party['publicId']));
        self::assertNotNull($session);
        self::assertArrayNotHasKey('uuid', $party);
        $guest = $this->createTestUser();
        // The join admits only a user the host has invited.
        $invited = $this->authenticatedRequest('PUT', '/api/party/sessions/' . $party['publicId'] . '/invitations/' . $guest->getPublicId()->toString(), $host);
        self::assertSame(204, $invited->getStatusCode(), (string) $invited->getContent());

        $envelope = self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new JoinPartySessionCommand($guest->getId(), $session->getId()),
        );

        $membership = $envelope->last(PartyMemberResultStamp::class)?->getMembership();
        self::assertNotNull($membership);
        self::assertSame($guest->getId()->toString(), $membership->participant->getUserId()->toString());
        self::assertSame($session->getId()->toString(), $membership->participant->getSessionId()->toString());
        self::assertSame('member', $membership->role->value);
    }
}
