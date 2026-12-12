<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;

/**
 * A user who may host finds people to invite by part of their display name: at most ten enabled
 * accounts that have not expired, people they took part in parties with first, each with their
 * display name and public ID alone. Every name here carries a token of the test's own, so the
 * search finds only the accounts the test made.
 */
final class PartyPeopleSearchTest extends TestCase
{
    use PartyFixtures;

    private const URI = '/api/party/people';

    private string $token;
    private User $caller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = 'zq' . bin2hex(random_bytes(4));
        $this->caller = $this->createTestUser(name: 'Caller ' . $this->token);
    }

    public function testACallerWhoIsNotSignedInIsUnauthorized(): void
    {
        $this->assertJsonResponse($this->anonymousRequest('GET', self::URI . '?q=' . $this->token), 401);
    }

    public function testFindsAtMostTenPeopleByPartOfTheirNameIgnoringCaseAndNeverTheCaller(): void
    {
        $names = [];
        $token = strtoupper($this->token);
        for ($index = 0; $index < 12; ++$index) {
            $names[] = $this->person(sprintf('Person %s %02d', $token, $index))->getName();
        }

        $found = $this->search($this->token);

        self::assertCount(10, $found);
        self::assertSame(array_slice($names, 0, 10), array_column($found, 'displayName'), 'Ordered by name.');
        foreach ($found as $person) {
            self::assertSame(['userId', 'displayName'], array_keys($person));
        }
        self::assertNotContains($this->caller->getPublicId()->toString(), array_column($found, 'userId'));
    }

    public function testAQueryShorterThanTwoCharactersFindsNobody(): void
    {
        $this->person('A' . $this->token);

        self::assertSame([], $this->search('a'));
        self::assertSame([], $this->search(' a '));
        self::assertSame([], $this->search(''));
        $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI, $this->caller), 200);
    }

    public function testDisabledAndExpiredAccountsAndEmailAddressesAreNeverFound(): void
    {
        $enabled = $this->person('Enabled ' . $this->token);
        $disabled = $this->person('Disabled ' . $this->token);
        $expiredGuest = $this->person('Expired guest ' . $this->token);
        $guest = $this->person('Guest ' . $this->token);
        $byAddress = $this->createTestUser(email: $this->token . '-mail@baander.app', name: 'Somebody else');
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('UPDATE users SET disabled = true WHERE id = ?', [$disabled->getId()->toString()]);
        $connection->executeStatement("UPDATE users SET guest_expires_at = now() - interval '1 minute' WHERE id = ?", [$expiredGuest->getId()->toString()]);
        $connection->executeStatement("UPDATE users SET guest_expires_at = now() + interval '1 day' WHERE id = ?", [$guest->getId()->toString()]);

        $found = $this->search($this->token);

        self::assertEqualsCanonicalizing(
            [$enabled->getPublicId()->toString(), $guest->getPublicId()->toString()],
            array_column($found, 'userId'),
        );
        self::assertNotContains($byAddress->getPublicId()->toString(), array_column($found, 'userId'));
        self::assertSame([], $this->search($this->token . '-mail'));
    }

    public function testPeopleTheCallerTookPartInPartiesWithComeFirst(): void
    {
        $stranger = $this->person('Aaron ' . $this->token);
        $companion = $this->person('Zelda ' . $this->token);
        $library = $this->library();
        $video = $this->video($library);
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($this->caller->getId(), $library->getId());
        $party = $this->createParty($this->caller, $video);
        $this->invite($this->caller, $companion, $party);
        $this->join($companion, $party);

        self::assertSame(
            [$companion->getPublicId()->toString(), $stranger->getPublicId()->toString()],
            array_column($this->search($this->token), 'userId'),
        );
    }

    public function testACallerWhoMayNotHostIsRefused(): void
    {
        $this->person('Someone ' . $this->token);
        $changed = $this->authenticatedRequest(
            'PUT',
            '/api/admin/users/' . $this->caller->getPublicId()->toString() . '/settings/party.may_host',
            $this->createSuperAdminUser(),
            ['value' => false],
        );
        $this->assertJsonResponse($changed, 200);

        $refused = $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . '?q=' . $this->token, $this->caller), 409, 'error')['error'];

        self::assertSame(['reason' => 'party_may_not_host'], $refused['details']);
    }

    private function person(string $name): User
    {
        return $this->createTestUser(name: $name);
    }

    /** @return list<array<string, mixed>> */
    private function search(string $query): array
    {
        $response = $this->authenticatedRequest('GET', self::URI . '?q=' . rawurlencode($query), $this->caller);

        return $this->assertJsonResponse($response, 200, 'data')['data'];
    }
}
