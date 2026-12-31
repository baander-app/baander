<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Activity\Application\Port\LoveKind;
use App\Auth\Domain\Model\User;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\Publication;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

/** What a member marks a whole title with: all issues as read, the way back, and a love. */
final class PublicationMarkTest extends TestCase
{
    use BuildsReadingLibrary;

    private User $member;
    private Library $library;
    private Publication $weekly;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->library = $this->library($this->member);
        $this->weekly = $this->publication($this->library, 'Sample Weekly');
    }

    public function testMarkingAllIssuesAsReadLeavesTheReadOnesAloneAndNamesTheLostPlaces(): void
    {
        [$unread, $begun, $read, $again, $gone] = $this->fiveIssues();
        $before = $this->state($again);
        self::assertSame([4, 2, 1], $this->counts());

        $answer = $this->send('PUT', $this->path() . '/read', $this->member, []);

        self::assertSame([2, [['issue' => $begun->getPublicId()->toString(), 'page' => 12]]], [$answer['issues'], $answer['places']]);
        self::assertMatchesRegularExpression('/T\d\d:\d\d:\d\d\.\d{6}\+00:00$/', $answer['readAt']);
        self::assertSame([4, 0, 0], $this->counts());
        self::assertSame([null, null], [$this->state($unread)['page'], $this->state($begun)['page']]);
        self::assertSame($before, $this->state($again), 'An issue that is read a second time keeps its place.');
        self::assertSame('2026-12-20T10:00:00+00:00', $this->state($read)['readAt']);
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM reading_positions WHERE issue_id = ?', [$gone->getId()->toString()]));

        $repeated = $this->send('PUT', $this->path() . '/read', $this->member, []);
        self::assertSame([0, []], [$repeated['issues'], $repeated['places']]);
    }

    public function testItsOwnAnswerUndoesTheMark(): void
    {
        [$unread, $begun, $read, $again] = $this->fiveIssues();
        $answer = $this->send('PUT', $this->path() . '/read', $this->member, []);

        self::assertSame(['issues' => 2], $this->undo($answer));

        self::assertSame([4, 2, 1], $this->counts());
        self::assertSame([null, null], [$this->state($unread)['page'], $this->state($unread)['readAt']]);
        self::assertSame([12, null], [$this->state($begun)['page'], $this->state($begun)['readAt']]);
        self::assertSame('2026-12-20T10:00:00+00:00', $this->state($read)['readAt']);
        self::assertSame(3, $this->state($again)['page']);
        self::assertSame(['issues' => 0], $this->undo($answer), 'A repeated request changes nothing.');
        $late = $this->report($begun, 2, '2026-12-22T10:00:00Z');
        self::assertSame(12, $late['page'], 'A report from before the mark, which arrives late, changes nothing.');
    }

    public function testTheWayBackLeavesWhatTheMemberDidSince(): void
    {
        [$unread, $begun] = $this->fiveIssues();
        $answer = $this->send('PUT', $this->path() . '/read', $this->member, []);
        $this->send('PUT', '/api/reading/issues/' . $begun->getPublicId()->toString() . '/read', $this->member, ['read' => true]);
        $this->report($unread, 5, new DateTimeImmutable('+1 second')->format('Y-m-d\TH:i:s\Z'));

        self::assertSame(['issues' => 0], $this->undo($answer));

        self::assertSame(5, $this->state($unread)['page']);
        self::assertNotNull($this->state($begun)['readAt']);
    }

    public function testTheWayBackBelongsToItsMemberAndItsTitle(): void
    {
        $this->fiveIssues();
        $answer = $this->send('PUT', $this->path() . '/read', $this->member, []);
        $other = $this->createTestUser();
        static::getContainer()->get(LibraryAccessPortInterface::class)->grant(Uuid::fromString($other->getId()->toString()), $this->library->getId());
        $daily = $this->publication($this->library, 'Another Daily');
        $this->issue($daily, 'Another.Daily.30.12.2026.pdf');

        self::assertSame(['issues' => 0], $this->undo($answer, member: $other));
        self::assertSame(['issues' => 0], $this->undo($answer, $daily));
        self::assertSame([4, 0, 0], $this->counts());
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('refusedAnswers')]
    public function testAnAnswerThatIsNoneIsRefused(array $change): void
    {
        $this->issue($this->weekly, 'Sample.Weekly.Week.52.2026.pdf');

        $response = $this->authenticatedRequest('POST', $this->path() . '/read/undo', $this->member, [...['readAt' => '2026-12-31T10:00:00.123456+00:00', 'places' => []], ...$change]);

        self::assertSame(422, $response->getStatusCode());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedAnswers(): iterable
    {
        $id = str_repeat('a', 21);
        yield 'no time' => [['readAt' => '']];
        yield 'a time that is none' => [['readAt' => 'yesterday']];
        yield 'places that are no list' => [['places' => 'none']];
        yield 'an id that is none' => [['places' => [['issue' => 'x', 'page' => 1]]]];
        yield 'page 0' => [['places' => [['issue' => $id, 'page' => 0]]]];
        yield 'a page as a text' => [['places' => [['issue' => $id, 'page' => '3']]]];
        yield 'a page that no column holds' => [['places' => [['issue' => $id, 'page' => 2_147_483_648]]]];
        yield 'too many places' => [['places' => array_fill(0, 10_001, ['issue' => $id, 'page' => 1])]];
    }

    public function testUnreadIssuesAloneAndTheOldestFirst(): void
    {
        [$unread, $begun] = $this->fiveIssues();
        $issues = fn (string $query): array => array_column($this->read($this->path() . '/issues' . $query, $this->member), 'publicId');
        $all = $issues('');

        self::assertSame([$begun->getPublicId()->toString(), $unread->getPublicId()->toString()], $issues('?unread=true'));
        self::assertSame([$unread->getPublicId()->toString(), $begun->getPublicId()->toString()], $issues('?unread=1&sort=date_asc'));
        self::assertSame($all, $issues('?unread=false&sort=date_desc'));
        self::assertSame(array_reverse($all), $issues('?sort=date_asc'));

        $this->send('PUT', $this->path() . '/read', $this->member, []);

        $none = $this->assertJsonResponse($this->authenticatedRequest('GET', $this->path() . '/issues?unread=true', $this->member), 200, 'data');
        self::assertSame([[], 0], [$none['data'], $none['meta']['total']]);
        foreach (['?unread=maybe', '?sort=oldest', '?sort='] as $query) {
            self::assertSame(400, $this->authenticatedRequest('GET', $this->path() . '/issues' . $query, $this->member)->getStatusCode(), $query);
        }
        self::assertSame(404, $this->authenticatedRequest('GET', '/api/reading/publications/' . new PublicId()->toString() . '/issues?unread=true', $this->member)->getStatusCode());
    }

    public function testTheOldestFirstIsTheOrderOfTheReaderAcrossYearsAndWithoutADate(): void
    {
        foreach (['Nr.12', 'Nr.7', 'Week.1.2027', 'Week.53.2026', 'December.2026', 'Nr.3.2026', 'Special'] as $name) {
            $this->issue($this->weekly, "Sample.Weekly.$name.pdf");
        }
        $newest = $this->read($this->path() . '/issues', $this->member);

        $oldest = $this->read($this->path() . '/issues?sort=date_asc', $this->member);

        self::assertSame(array_reverse(array_column($newest, 'publicId')), array_column($oldest, 'publicId'));
        foreach ($oldest as $place => $issue) {
            $next = $this->read('/api/reading/issues/' . $issue['publicId'], $this->member)['next']['publicId'] ?? null;
            self::assertSame($oldest[$place + 1]['publicId'] ?? null, $next);
        }
        $pages = [...$this->read($this->path() . '/issues?sort=date_asc&limit=4', $this->member), ...$this->read($this->path() . '/issues?sort=date_asc&limit=4&page=2', $this->member)];
        self::assertSame($oldest, $pages);
    }

    public function testLovedTitlesComeFirstAndEachPartIsByTitle(): void
    {
        $titles = ['Avisen', 'Bladet', 'Citat', 'Dagen'];
        foreach ($titles as $title) {
            $this->issue($this->publication($this->library, $title), "$title.Week.52.2026.pdf");
        }
        $listed = fn (string $query, ?User $member = null): array => array_column($this->read('/api/reading/publications' . $query, $member ?? $this->member), 'loved', 'title');

        self::assertSame(['publicationPublicId' => $this->idOf('Dagen'), 'favorited' => true], $this->send('PUT', $this->lovePath('Dagen'), $this->member, []));
        $this->send('PUT', $this->lovePath('Bladet'), $this->member, []);
        $this->send('PUT', $this->lovePath('Bladet'), $this->member, []);

        self::assertSame(['Bladet' => true, 'Dagen' => true, 'Avisen' => false, 'Citat' => false], $listed('?sort=loved_desc'));
        self::assertSame(['Avisen' => false, 'Citat' => false], $listed('?sort=loved_desc&limit=2&page=2'));
        self::assertSame(['Avisen' => false, 'Bladet' => true, 'Citat' => false, 'Dagen' => true], $listed(''));
        self::assertSame($listed(''), $listed('?sort=title_asc'));
        self::assertSame(array_fill_keys($titles, false), $listed('?sort=loved_desc', $this->createAdminUser()), 'Nobody else loves them.');
        self::assertSame(['Bladet' => true], $listed('?sort=loved_desc&q=bladet'));
        self::assertSame(400, $this->authenticatedRequest('GET', '/api/reading/publications?sort=loved', $this->member)->getStatusCode());

        self::assertSame(['publicationPublicId' => $this->idOf('Bladet'), 'favorited' => false], $this->send('DELETE', $this->lovePath('Bladet'), $this->member, []));
        $this->send('DELETE', $this->lovePath('Bladet'), $this->member, []);
        self::assertSame(['Dagen' => true, 'Avisen' => false, 'Bladet' => false, 'Citat' => false], $listed('?sort=loved_desc'));
    }

    public function testALoveStaysWithARenamedTitleAndWaitsForTheAccess(): void
    {
        $this->issue($this->weekly, 'Sample.Weekly.Week.52.2026.pdf');
        $this->library($this->member);
        $love = '/api/user/publications/loved/' . $this->weekly->getState()->publicId->toString();
        $this->send('PUT', $love, $this->member, []);

        $this->send('PATCH', '/api/admin/reading/publications/' . $this->weekly->getState()->publicId->toString(), $this->createAdminUser(), ['title' => 'Prøveugen']);
        self::assertSame(['Prøveugen', true], array_values(array_intersect_key($this->read($this->path(), $this->member), ['title' => 0, 'loved' => 0])));

        $access = static::getContainer()->get(LibraryAccessPortInterface::class);
        $member = Uuid::fromString($this->member->getId()->toString());
        $access->revoke($member, $this->library->getId());
        foreach ([['PUT', $love], ['DELETE', $love], ['PUT', $this->path() . '/read']] as [$method, $path]) {
            self::assertSame(404, $this->authenticatedRequest($method, $path, $this->member)->getStatusCode(), "$method $path");
        }
        self::assertSame(404, $this->authenticatedRequest('POST', $this->path() . '/read/undo', $this->member, ['readAt' => '2026-12-31T10:00:00Z', 'places' => []])->getStatusCode());
        $access->grant($member, $this->library->getId());
        self::assertTrue($this->read($this->path(), $this->member)['loved']);
    }

    public function testTheOtherLovesKnowNoTitles(): void
    {
        $this->issue($this->weekly, 'Sample.Weekly.Week.52.2026.pdf');
        $title = $this->weekly->getState()->publicId;
        $this->send('PUT', '/api/user/publications/loved/' . $title->toString(), $this->member, []);

        foreach (['songs', 'albums', 'artists', 'movies'] as $kind) {
            self::assertSame([], $this->read("/api/user/$kind/loved", $this->member), $kind);
        }
        $this->expectException(LogicException::class);
        static::getContainer()->get(MemberLoveInterface::class)
            ->set(Uuid::fromString($this->member->getId()->toString()), LoveKind::Publication, LibraryReadScope::unrestricted(), $title, true);
    }

    public function testEachChangeIsAnnouncedOnceToItsMemberAlone(): void
    {
        $this->fiveIssues();
        $announced = fn (): array => $this->connection()->fetchAllNumeric('DELETE FROM query_change_inbox RETURNING family, scope_kind, scope_id');
        $announced();
        $expected = [['activity', 'user', $this->member->getId()->toString()]];

        $answer = $this->send('PUT', $this->path() . '/read', $this->member, []);
        // New rows and changed ones are captured by a trigger each, and the projection makes one change of both.
        self::assertSame($expected, array_unique($announced(), SORT_REGULAR));
        $this->undo($answer);
        self::assertSame($expected, $announced());
        $love = '/api/user/publications/loved/' . $this->weekly->getState()->publicId->toString();
        $this->send('PUT', $love, $this->member, []);
        self::assertSame($expected, $announced());
        $this->send('PUT', $love, $this->member, []);
        self::assertSame([], $announced(), 'The love was there already.');
        $this->send('DELETE', $love, $this->member, []);
        self::assertSame($expected, $announced());
    }

    public function testNobodyMarksATitleWithoutAnAccount(): void
    {
        $id = $this->weekly->getState()->publicId->toString();
        foreach ([['PUT', $this->path() . '/read'], ['POST', $this->path() . '/read/undo'], ['PUT', "/api/user/publications/loved/$id"], ['DELETE', "/api/user/publications/loved/$id"]] as [$method, $path]) {
            self::assertSame(401, $this->anonymousRequest($method, $path)->getStatusCode(), "$method $path");
        }
    }

    /**
     * Weeks 48 to 52 in this order: never opened, begun, read, read and begun again, and one without a file.
     *
     * @return array{Issue, Issue, Issue, Issue, Issue}
     */
    private function fiveIssues(): array
    {
        $issues = array_map(fn (int $week): Issue => $this->issue($this->weekly, "Sample.Weekly.Week.$week.2026.pdf", pages: 60), range(48, 52));
        $this->report($issues[1], 12, '2026-12-21T10:00:00Z');
        $this->report($issues[2], 60, '2026-12-20T10:00:00Z');
        $this->report($issues[3], 60, '2026-12-20T10:00:00Z');
        $this->report($issues[3], 3, '2026-12-21T10:00:00Z');
        $this->removeFilesOf($issues[4]);

        return [$issues[0], $issues[1], $issues[2], $issues[3], $issues[4]];
    }

    /** @return array{int, int, int} all, unread and begun issues as the title counts them */
    private function counts(): array
    {
        $title = $this->read($this->path(), $this->member);

        return [$title['issueCount'], $title['unreadCount'], $title['startedCount']];
    }

    /** @return array{page: ?int, readAt: ?string, updatedAt: ?string} */
    private function report(Issue $issue, int $page, string $observedAt): array
    {
        return $this->send('PUT', '/api/reading/issues/' . $issue->getPublicId()->toString() . '/position', $this->member, ['page' => $page, 'observedAt' => $observedAt]);
    }

    /** @return array{page: ?int, readAt: ?string, updatedAt: ?string} */
    private function state(Issue $issue): array
    {
        return $this->read('/api/reading/issues/' . $issue->getPublicId()->toString(), $this->member)['reading'];
    }

    /**
     * @param array<array-key, mixed> $answer
     *
     * @return array<array-key, mixed>
     */
    private function undo(array $answer, ?Publication $publication = null, ?User $member = null): array
    {
        return $this->send('POST', $this->path($publication) . '/read/undo', $member ?? $this->member, $answer);
    }

    private function idOf(string $title): string
    {
        return (string) $this->connection()->fetchOne('SELECT public_id FROM publications WHERE title = ?', [$title]);
    }

    private function lovePath(string $title): string
    {
        return '/api/user/publications/loved/' . $this->idOf($title);
    }

    private function path(?Publication $publication = null): string
    {
        return '/api/reading/publications/' . ($publication ?? $this->weekly)->getState()->publicId->toString();
    }
}
