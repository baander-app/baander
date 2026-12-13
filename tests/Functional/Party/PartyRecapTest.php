<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Party\Application\Command\PurgeEndedPartiesCommand;
use App\Scheduler\Application\CommandHandler\ExecuteScheduledJobHandler;
use App\Scheduler\Application\DTO\SchedulerOccurrence;
use App\Scheduler\Application\Port\ScheduledJobPortInterface;
use App\Scheduler\Domain\ValueObject\JobType;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An ended party's recap lists what played and was skipped, in queue order, with who added each
 * item. Everyone who took part reads it for 30 days after the end, unless they were removed; a
 * jam's recap saves as a playlist of the songs the saver can see on their own. A daily purge then
 * deletes the party, and its link answers as for a party that does not exist.
 */
final class PartyRecapTest extends TestCase
{
    use PartyCatalogFixtures;
    use PartyFixtures;

    /** The answer a caller without the recap gets: the body of a party that does not exist. */
    private const string MISSING = '{"error":{"message":"Resource not found.","code":404}}';

    public function testSavingAJamsRecapKeepsTheSongsTheSaverCanSeeAndMarksTheRestUnavailable(): void
    {
        [$shared, , [$one, $two, $three]] = $this->album(['Song two', 'Song three', 'Song one']);
        [$hidden, , [$hiddenOne, $hiddenTwo]] = $this->album(['Hidden two', 'Hidden one']);
        $ben = $this->person('Ben', $shared, $hidden);
        $anna = $this->person('Anna', $shared);
        $jam = $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI, $ben, [
            'kind' => 'jam',
            'playback' => [
                'current' => self::reference($one),
                'position' => 5,
                'queue' => array_map(self::reference(...), [$hiddenOne, $two, $hiddenTwo, $two, $three]),
            ],
        ]), 201, 'data')['data'];
        $party = $jam['publicId'];
        $this->invite($ben, $anna, $party);
        $this->join($anna, $party);

        // Song one plays to its end. The first skip starts the next song without the countdown,
        // and the other four pass over the next four songs, which leaves the jam on Song three.
        $this->reportEnded($ben, $party, $jam['currentItem']['publicId']);
        foreach (range(1, 5) as $skip) {
            $this->command($ben, $party, 'skip');
        }
        $this->end($ben, $party);

        $recap = $this->recap($anna, $party);
        self::assertSame(['Song one', 'Hidden one', 'Song two', 'Hidden two', 'Song two'], array_column($recap['items'], 'title'));
        self::assertSame(['played', 'skipped', 'skipped', 'skipped', 'skipped'], array_column($recap['items'], 'state'), 'The song the jam stood on when it ended is not part of the recap.');
        self::assertSame(array_fill(0, 5, $ben->getPublicId()->toString()), array_column($recap['items'], 'addedBy'));
        self::assertSame(array_fill(0, 5, 'Ben'), array_column($recap['items'], 'addedByName'));
        $items = array_column($recap['items'], 'publicId');

        $saved = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', $this->recapUri($party) . '/playlist', $anna, ['name' => 'Friday jam']),
            201,
            'data',
        )['data'];

        self::assertSame([$items[0], $items[2], $items[4]], $saved['saved']);
        self::assertSame([$items[1], $items[3]], $saved['unavailable']);
        $playlist = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT id, name, user_id, is_public FROM playlists WHERE public_id = :playlist',
            ['playlist' => $saved['playlistId']],
        ) ?: self::fail('The saved playlist is not stored.');
        self::assertSame(['Friday jam', $anna->getId()->toString(), false], [$playlist['name'], $playlist['user_id'], $playlist['is_public']]);
        self::assertSame(
            [$one->getPublicId()->toString(), $two->getPublicId()->toString()],
            $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT song.public_id FROM playlist_song entry JOIN songs song ON song.id = entry.song_id WHERE entry.playlist_id = :playlist ORDER BY entry.position',
                ['playlist' => $playlist['id']],
            ),
            'The playlist holds each song Anna can see once, in the order the jam played them.',
        );
    }

    public function testAMemberWhoLeftBeforeTheEndReadsTheRecapAndARemovedMemberOrANeverMemberSeesOnlyThatItEnded(): void
    {
        $library = $this->library();
        $host = $this->person('Host', $library);
        $left = $this->person('Left early', $library);
        $removed = $this->person('Removed', $library);
        $outsider = $this->person('Outsider', $library);
        $party = $this->createParty($host, $this->video($library));
        foreach ([$left, $removed] as $member) {
            $this->invite($host, $member, $party);
            $this->join($member, $party);
        }
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/leave', $left), 200);
        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', self::PARTY_SESSIONS_URI . $party . '/members/' . $removed->getPublicId()->toString(), $host));
        $this->command($host, $party, 'skip');

        $running = $this->authenticatedRequest('GET', $this->recapUri($party), $host);
        self::assertSame([404, self::MISSING], [$running->getStatusCode(), $running->getContent()], 'A running party has no recap yet.');

        $this->end($host, $party);

        self::assertSame(['ended', true], $this->previewStatus($left, $party));
        $recap = $this->recap($left, $party);
        self::assertSame($party, $recap['publicId']);
        self::assertSame('watch_party', $recap['kind']);
        self::assertNotNull($recap['endedAt']);
        self::assertSame([[
            'mediaKind' => 'video',
            'state' => 'skipped',
            'title' => 'Party test movie',
            'subtitle' => null,
            'addedBy' => $host->getPublicId()->toString(),
            'addedByName' => 'Host',
        ]], array_map(static fn (array $item): array => array_diff_key($item, ['publicId' => true, 'mediaId' => true]), $recap['items']));

        foreach ([$removed, $outsider] as $user) {
            self::assertSame(['ended', false], $this->previewStatus($user, $party));
            $refused = $this->authenticatedRequest('GET', $this->recapUri($party), $user);
            self::assertSame([404, self::MISSING], [$refused->getStatusCode(), $refused->getContent()]);
            $refusedSave = $this->authenticatedRequest('POST', $this->recapUri($party) . '/playlist', $user, ['name' => 'Not mine']);
            self::assertSame([404, self::MISSING], [$refusedSave->getStatusCode(), $refusedSave->getContent()]);
        }

        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->recapUri($party) . '/playlist', $left, ['name' => 'Movie night']), 422);
        self::assertSame(0, $this->playlistCount($left), 'A watch party\'s recap holds videos, which a playlist does not.');
    }

    public function testTheRecapNamesAnAdderWhoseAccountIsGoneByTheNameTheyHad(): void
    {
        $library = $this->library();
        $host = $this->person('Host', $library);
        $mia = $this->person('Mia', $library);
        $party = $this->createParty($host, $this->video($library));
        $this->invite($host, $mia, $party);
        $this->join($mia, $party);
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/queue', $mia, [
            'requestId' => Uuid::v4()->toString(),
            'item' => ['type' => 'video', 'id' => $this->video($library)->getPublicId()->toString()],
        ]), 200);
        $this->command($host, $party, 'skip');
        $this->command($host, $party, 'skip');
        $this->end($host, $party);

        $this->bus()->dispatch(new DeleteUserCommand($mia->getPublicId()->toString()));

        $items = $this->recap($host, $party)['items'];
        self::assertSame([$host->getPublicId()->toString(), null], array_column($items, 'addedBy'));
        self::assertSame(['Host', 'Mia'], array_column($items, 'addedByName'), 'A deleted adder keeps the name they had; clients show them as a former member.');
    }

    public function testThirtyDaysAfterItsEndARecapIsGoneAndThePurgeDeletesTheParty(): void
    {
        $library = $this->library();
        [$oldHost, $old] = $this->endedParty($library);
        [$recentHost, $recent] = $this->endedParty($library);
        $runningHost = $this->person('Running', $library);
        $running = $this->createParty($runningHost, $this->video($library));
        $this->endedDaysAgo($old, 31);
        // A minute before its thirtieth day ends, a recap is still readable and its party kept.
        $this->endedAgo($recent, "INTERVAL '30 days' - INTERVAL '1 minute'");

        self::assertSame(['ended', false], $this->previewStatus($oldHost, $old));
        $gone = $this->authenticatedRequest('GET', $this->recapUri($old), $oldHost);
        self::assertSame([404, self::MISSING], [$gone->getStatusCode(), $gone->getContent()]);
        self::assertSame(['ended', true], $this->previewStatus($recentHost, $recent));

        $purge = new CommandTester(new Application($this->client->getKernel())->find('app:party:purge'));
        self::assertSame(Command::SUCCESS, $purge->execute([]), $purge->getDisplay());
        self::assertStringContainsString('Deleted 1 party that ended 30 or more days ago.', $purge->getDisplay());

        self::assertSame(['sessions' => 0, 'items' => 0, 'participants' => 0, 'invitations' => 0], $this->rowsOf($old));
        $preview = $this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $old . '/preview', $oldHost);
        self::assertSame([404, self::MISSING], [$preview->getStatusCode(), $preview->getContent()], 'After the purge the link answers as for a party that does not exist.');
        self::assertCount(1, $this->recap($recentHost, $recent)['items']);
        $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $running, $runningHost), 200);
    }

    public function testTheScheduledJobAndTheConsoleCommandRunTheSamePurge(): void
    {
        $job = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT id, expression, job_type, status, parameters::text AS parameters FROM scheduled_jobs WHERE command = :command',
            ['command' => PurgeEndedPartiesCommand::class],
        ) ?: self::fail('The daily party purge is not scheduled.');
        self::assertSame(['45 4 * * *', 'messenger', 'active', '[]'], [$job['expression'], $job['job_type'], $job['status'], $job['parameters']]);

        $library = $this->library();
        [, $scheduled] = $this->endedParty($library);
        [, $console] = $this->endedParty($library);
        $this->endedDaysAgo($scheduled, 31);

        $this->runScheduledOccurrence(Uuid::fromString($job['id']));

        self::assertSame(
            'Deleted 1 party that ended 30 or more days ago.',
            $this->entityManager->getConnection()->fetchOne('SELECT last_result FROM scheduled_jobs WHERE id = :id', ['id' => $job['id']]),
        );
        self::assertSame(0, $this->rowsOf($scheduled)['sessions']);
        self::assertSame(1, $this->rowsOf($console)['sessions']);

        $this->endedDaysAgo($console, 31);
        $purge = new CommandTester(new Application($this->client->getKernel())->find('app:party:purge'));
        self::assertSame(Command::SUCCESS, $purge->execute([]), $purge->getDisplay());
        self::assertStringContainsString('Deleted 1 party that ended 30 or more days ago.', $purge->getDisplay());
        self::assertSame(0, $this->rowsOf($console)['sessions']);
    }

    /** The scheduler worker's path for one due occurrence of the seeded job. */
    private function runScheduledOccurrence(Uuid $jobId): void
    {
        $job = self::getContainer()->get(ScheduledJobPortInterface::class)->getById($jobId) ?? self::fail('The seeded job is gone.');
        self::getContainer()->get(ExecuteScheduledJobHandler::class)->executeOccurrence(new SchedulerOccurrence(
            Uuid::generate(),
            $job->getId(),
            new \DateTimeImmutable('2026-12-14T04:45:00Z'),
            JobType::Messenger,
            $job->getCommand(),
            $job->getParameters(),
            jobPublicId: $job->getPublicId(),
        ));
    }

    private function person(string $name, LibraryEntity ...$libraries): User
    {
        $user = $this->createTestUser(name: $name);
        foreach ($libraries as $library) {
            self::getContainer()->get(LibraryAccessPortInterface::class)->grant($user->getId(), $library->getId());
        }

        return $user;
    }

    /** @return array{User, string} the host and the public ID of a party they started and ended, with one item skipped */
    private function endedParty(LibraryEntity $library): array
    {
        $host = $this->person('Host', $library);
        $party = $this->createParty($host, $this->video($library));
        $this->command($host, $party, 'skip');
        $this->end($host, $party);

        return [$host, $party];
    }

    private function endedDaysAgo(string $party, int $days): void
    {
        $this->endedAgo($party, sprintf("INTERVAL '%d days'", $days));
    }

    private function endedAgo(string $party, string $interval): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE party_sessions SET ended_at = clock_timestamp() - (' . $interval . ') WHERE public_id = :party',
            ['party' => $party],
        );
    }

    /** @return array{sessions: int, items: int, participants: int, invitations: int} */
    private function rowsOf(string $party): array
    {
        $count = fn (string $sql): int => (int) $this->entityManager->getConnection()->fetchOne($sql, ['party' => $party]);
        $session = '(SELECT id FROM party_sessions WHERE public_id = :party)';

        return [
            'sessions' => $count('SELECT count(*) FROM party_sessions WHERE public_id = :party'),
            'items' => $count('SELECT count(*) FROM party_items WHERE session_id = ' . $session),
            'participants' => $count('SELECT count(*) FROM party_participants WHERE session_id = ' . $session),
            'invitations' => $count('SELECT count(*) FROM party_invitations WHERE session_id = ' . $session),
        ];
    }

    private function playlistCount(User $owner): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT count(*) FROM playlists WHERE user_id = :owner', ['owner' => $owner->getId()->toString()]);
    }

    private function recapUri(string $party): string
    {
        return self::PARTY_SESSIONS_URI . $party . '/recap';
    }

    /** @return array<string, mixed> */
    private function recap(User $user, string $party): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $this->recapUri($party), $user), 200, 'data')['data'];
    }

    /** @return array{string, bool} the preview's status and whether it offers the recap */
    private function previewStatus(User $user, string $party): array
    {
        $preview = $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $party . '/preview', $user), 200, 'data')['data'];

        return [$preview['status'], $preview['recap']];
    }

    private function command(User $user, string $party, string $action): void
    {
        $this->assertJsonResponse(
            $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/commands', $user, ['requestId' => Uuid::v4()->toString(), 'action' => $action]),
            200,
        );
    }

    private function reportEnded(User $user, string $party, string $item): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/reports', $user, [
            'deviceId' => 'living-room',
            'itemId' => $item,
            'health' => 'in_sync',
            'loaded' => true,
            'ended' => true,
        ]), 200);
    }

    private function end(User $host, string $party): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::PARTY_SESSIONS_URI . $party, $host), 200);
    }

    private function bus(): MessageBusInterface
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }
}
