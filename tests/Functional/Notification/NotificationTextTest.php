<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Notification\Application\DTO\CreateNotificationCommand;
use App\Notification\Domain\Model\Notification;
use App\Notification\Domain\Repository\NotificationRepositoryInterface;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Party\Domain\Event\PartyInvitationIssued;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Messenger\MessageBusInterface;

/** An event can have several texts, and the list says the one that was meant in the language of whoever reads it. */
final class NotificationTextTest extends TestCase
{
    #[TestWith([false, 'en', 'Party invitation', 'Ghita Nørby invited you to their jam.'])]
    #[TestWith([true, 'en', 'You can join the party', 'Ghita Nørby let you into their jam. Open its link to join.'])]
    #[TestWith([true, 'da', 'Du kan være med i partyet', 'Ghita Nørby har lukket dig ind i sin jam. Åbn linket for at være med.'])]
    public function testAnAdmissionIsNoInvitation(bool $isAdmitted, string $language, string $title, string $body): void
    {
        $member = $this->createTestUser(name: 'Ove Sprogøe');
        $payload = ['user_id' => $member->getId()->toString(), 'party_id' => new PublicId()->toString(), 'kind' => 'jam', 'host_name' => 'Ghita Nørby', 'admitted' => $isAdmitted];
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateNotificationCommand(PartyInvitationIssued::class, $payload, 'party.invited'));

        $headers = [BaanderHeader::TestUserId->serverKey() => $member->getId()->toString(), 'HTTP_ACCEPT_LANGUAGE' => $language];
        $this->client->request('GET', '/api/notifications/', server: $headers);
        [$listed] = $this->assertJsonResponse($this->client->getResponse(), 200, 'data')['data'];
        $this->client->request('PATCH', "/api/notifications/{$listed['publicId']}/read", server: $headers);
        $read = $this->assertJsonResponse($this->client->getResponse(), 200, 'data')['data'];

        self::assertSame([$title, $body], [$listed['title'], $listed['body']]);
        self::assertSame([$title, $body], [$read['title'], $read['body']]);
        self::assertSame(['title', 'body'], array_keys($listed['parameters']));
    }

    /** As those that were stored before the texts were named. */
    public function testANotificationWithoutNamedTextsHasThoseOfItsEvent(): void
    {
        $member = $this->createTestUser(name: 'Ove Sprogøe');
        $stored = Notification::create($member->getId(), NotificationCategory::BackgroundJobs, 'library.scan_completed', 'Old', 'Old', parameters: ['title' => [], 'body' => ['filesDiscovered' => 3, 'filesProcessed' => 2, 'pdfFilesLeftOut' => 0]]);
        static::getContainer()->get(NotificationRepositoryInterface::class)->save($stored);

        [$listed] = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/notifications/', $member), 200, 'data')['data'];

        self::assertSame(['Library scan completed', 'Scan completed: 3 files discovered, 2 processed.'], [$listed['title'], $listed['body']]);
    }
}
