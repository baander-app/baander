<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Notification\Application\DTO\CreateNotificationCommand;
use App\Notification\Domain\Model\Notification;
use App\Notification\Domain\Repository\NotificationRepositoryInterface;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Party\Domain\Event\PartyInvitationIssued;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The notification list names the party of a party invitation by its public ID, so the
 * notification's Join opens the party. Every other notification names no party, and the rest of
 * a notification's stored reference data, which can hold internal IDs, stays out of the list.
 */
final class NotificationPartyLinkTest extends TestCase
{
    use PartyFixtures;

    public function testTheInvitedUsersListNamesThePartyOnlyOnTheInvitation(): void
    {
        $library = $this->library();
        $host = $this->viewer($library);
        $invitee = $this->viewer($library);
        $party = $this->createParty($host, $this->video($library));
        $this->invite($host, $invitee, $party);
        $invitation = $this->notifyOfTheRecordedInvitation($invitee->getId());

        $album = Uuid::generate()->toString();
        $albumAdded = Notification::create(
            $invitee->getId(),
            NotificationCategory::MediaChanges,
            'album.created',
            'Album added',
            'A new album is in the library.',
            referenceData: ['album_id' => $album],
        );
        // A party notification that names no party.
        $invitationWithoutParty = Notification::create($invitee->getId(), NotificationCategory::Party, 'party.invited', 'Party invitation', 'Anna invited you to their jam.');
        $repository = self::getContainer()->get(NotificationRepositoryInterface::class);
        self::assertInstanceOf(NotificationRepositoryInterface::class, $repository);
        $repository->save($albumAdded);
        $repository->save($invitationWithoutParty);

        $response = $this->authenticatedRequest('GET', '/api/notifications/', $invitee);
        $listed = array_column($this->assertJsonResponse($response, 200, 'data')['data'], null, 'publicId');

        self::assertSame($party, $listed[$invitation]['party']);
        foreach ([$albumAdded, $invitationWithoutParty] as $notification) {
            $entry = $listed[$notification->getPublicId()->toString()];
            self::assertArrayHasKey('party', $entry);
            self::assertNull($entry['party'], $notification->getEventType());
        }
        self::assertStringNotContainsString($album, (string) $response->getContent());
    }

    /** @return string the public ID of the notification the invitation event recorded for the user gives them */
    private function notifyOfTheRecordedInvitation(Uuid $user): string
    {
        $connection = $this->entityManager->getConnection();
        $payload = $connection->fetchOne(
            "SELECT payload FROM domain_event_outbox WHERE event_name = 'party.invited' AND payload->>'user_id' = ?",
            [$user->toString()],
        );
        self::assertIsString($payload, 'The invitation records its event.');

        // What the notification bridge dispatches once the outbox relays the event.
        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch(new CreateNotificationCommand(PartyInvitationIssued::class, json_decode($payload, true, flags: JSON_THROW_ON_ERROR), 'party.invited'));

        $notification = $connection->fetchOne("SELECT public_id FROM notifications WHERE user_id = ? AND category = 'party'", [$user->toString()]);
        self::assertIsString($notification, 'The invitation event gives the user a Party notification.');

        return $notification;
    }
}
