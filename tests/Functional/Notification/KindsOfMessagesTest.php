<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Auth\Domain\Event\PasswordChanged;
use App\Auth\Domain\Model\User;
use App\Notification\Application\DTO\CreateNotificationCommand;
use App\Notification\Application\Settings\NotificationSettingDefinitions;
use App\Party\Domain\Event\PartyInvitationIssued;
use App\Shared\Application\Command\UpdateSystemSettingsCommand;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\TestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/** A member decides which kinds of messages are in the list, and the others still lead somewhere. */
final class KindsOfMessagesTest extends TestCase
{
    private const string CHOICES = '/api/notifications/preferences/';

    public function testAKindThatIsOffInTheAppIsNotInTheListAndStillOpens(): void
    {
        $member = $this->createTestUser(name: 'Ove Sprogøe');
        $this->choose($member, 'party', 'in_app', false);

        $this->invite($member);

        self::assertSame([], $this->titles($member));
        self::assertSame(0, $this->unread($member));
        $id = $this->entityManager->getConnection()->fetchOne('SELECT public_id FROM notifications');
        $opened = $this->assertJsonResponse($this->authenticatedRequest('PATCH', "/api/notifications/{$id}/read", $member), 200, 'data')['data'];
        self::assertSame('Party invitation', $opened['title']);
        self::assertNotNull($opened['party']);
    }

    public function testAKindThatIsTurnedOnAgainBringsNoOldMessages(): void
    {
        $member = $this->createTestUser(name: 'Ove Sprogøe');
        $this->choose($member, 'party', 'in_app', false);
        $this->invite($member);
        $this->choose($member, 'party', 'in_app', true);
        $this->invite($member);

        self::assertSame(['Party invitation'], $this->titles($member));
        self::assertSame(1, $this->unread($member));
    }

    public function testMessagesAboutTheAccountAreAlwaysInTheList(): void
    {
        $member = $this->createTestUser(name: 'Ghita Nørby');
        $this->choose($member, 'security', 'in_app', false);

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateNotificationCommand(PasswordChanged::class, ['user_id' => $member->getId()->toString()], 'user.password_changed'));

        self::assertCount(1, $this->titles($member));
    }

    public function testOnlyChoicesThatDoSomethingAreOffered(): void
    {
        $member = $this->createTestUser(name: 'Ghita Nørby');
        $all = ['background_jobs:in_app', 'background_jobs:push', 'party:in_app', 'party:push', 'podcasts:in_app', 'podcasts:push', 'security:push'];
        self::assertSame($all, $this->offeredWithoutEmail($member));

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new UpdateSystemSettingsCommand([NotificationSettingDefinitions::PUSH_ENABLED => false]));
        self::assertSame(['background_jobs:in_app', 'party:in_app', 'podcasts:in_app'], $this->offeredWithoutEmail($member));

        // A guest who was let in without an address.
        $this->entityManager->getConnection()->executeStatement('UPDATE users SET guest = TRUE, email = NULL WHERE id = :id', ['id' => $member->getId()->toString()]);
        $this->entityManager->clear();
        self::assertSame(['background_jobs:in_app', 'party:in_app', 'podcasts:in_app'], $this->offered($member));
    }

    private function invite(User $member): void
    {
        $payload = ['user_id' => $member->getId()->toString(), 'party_id' => new PublicId()->toString(), 'kind' => 'jam', 'host_name' => 'Ghita Nørby', 'admitted' => false];
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateNotificationCommand(PartyInvitationIssued::class, $payload, 'party.invited'));
    }

    private function choose(User $member, string $kind, string $channel, bool $isOn): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('PUT', self::CHOICES, $member, ['preferences' => [['category' => $kind, 'channel' => $channel, 'enabled' => $isOn]]]), 200);
    }

    /** @return list<string> */
    private function titles(User $member): array
    {
        return array_column($this->assertJsonResponse($this->authenticatedRequest('GET', '/api/notifications/', $member), 200, 'data')['data'], 'title');
    }

    private function unread(User $member): int
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/notifications/unread-count', $member), 200)['data']['count'];
    }

    /** @return list<string> without those that depend on the mail server of the environment */
    private function offeredWithoutEmail(User $member): array
    {
        return array_values(array_filter($this->offered($member), static fn (string $choice): bool => !str_ends_with($choice, ':email')));
    }

    /** @return list<string> */
    private function offered(User $member): array
    {
        $choices = $this->assertJsonResponse($this->authenticatedRequest('GET', self::CHOICES, $member), 200, 'data')['data'];
        $offered = array_map(static fn (array $choice): string => "{$choice['category']}:{$choice['channel']}", array_filter($choices, static fn (array $choice): bool => $choice['isOffered']));
        sort($offered);

        return $offered;
    }
}
