<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\PageMark;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class PageMarkTest extends TestCase
{
    use BuildsReadingLibrary;

    private User $member;
    private Library $library;
    private Publication $weekly;
    private Issue $issue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->library = $this->library($this->member);
        $this->weekly = $this->publication($this->library, 'Sample Weekly');
        $this->issue = $this->issue($this->weekly, 'Sample.Weekly.Week.52.2026.pdf', pages: 60);
    }

    public function testABookmarkIsThereForItsMemberAlone(): void
    {
        $administrator = $this->createAdminUser();

        $mark = $this->bookmark(40);

        self::assertSame(['publicId', 'kind', 'page', 'note', 'createdAt', 'updatedAt'], array_keys($mark));
        self::assertSame(['bookmark', 40, null], [$mark['kind'], $mark['page'], $mark['note']]);
        self::assertSame($mark['createdAt'], $mark['updatedAt']);
        self::assertSame([$mark], $this->marks());
        self::assertSame([], $this->read($this->path() . '/marks', $administrator));
        self::assertSame([], $this->read('/api/user/reading-marks', $administrator));
    }

    public function testARepeatedRequestChangesNothing(): void
    {
        $mark = $this->bookmark(40, ['note' => 'Opskrift på risalamande']);
        $this->connection()->executeStatement("UPDATE page_marks SET created_at = created_at - interval '1 day', updated_at = updated_at - interval '1 day'");
        $stored = $this->marks();

        self::assertSame($stored, [$this->bookmark(40, ['note' => 'Opskrift på risalamande'])]);
        self::assertSame($stored, [$this->bookmark(40)]);
        self::assertSame($mark['publicId'], $stored[0]['publicId']);
    }

    public function testANoteIsReplacedKeptAndRemoved(): void
    {
        $this->bookmark(40, ['note' => 'Første udkast']);

        self::assertSame("Til Ghita\nog Ove", $this->bookmark(40, ['note' => " Til\0 Ghita\r\nog Ove \n"])['note']);
        self::assertSame("Til Ghita\nog Ove", $this->bookmark(40)['note'], 'A device that has not seen the note does not erase it.');
        self::assertNull($this->bookmark(40, ['note' => ''])['note']);
        $this->bookmark(40, ['note' => 'Igen']);
        self::assertNull($this->bookmark(40, ['note' => null])['note']);
        self::assertCount(1, $this->marks());
    }

    public function testAChangedNoteMovesTheTimeOfTheChangeAlone(): void
    {
        $this->bookmark(40, ['note' => 'Før']);
        $this->connection()->executeStatement("UPDATE page_marks SET created_at = '2026-12-01 10:00:00+00', updated_at = '2026-12-01 10:00:00+00'");

        $changed = $this->bookmark(40, ['note' => 'Efter']);

        self::assertSame('2026-12-01T10:00:00+00:00', $changed['createdAt']);
        self::assertGreaterThan($changed['createdAt'], $changed['updatedAt']);
    }

    public function testRemovingABookmarkSucceedsWithAndWithoutOne(): void
    {
        $this->bookmark(39);
        $this->bookmark(40);

        foreach ([40, 40, 0] as $page) {
            self::assertSame(204, $this->remove($page));
        }

        self::assertSame([39], array_column($this->marks(), 'page'));
    }

    public function testMarksAreListedInTheOrderOfThePages(): void
    {
        foreach ([40, 1, 60, 2] as $page) {
            $this->bookmark($page);
        }

        self::assertSame([1, 2, 40, 60], array_column($this->marks(), 'page'));
    }

    public function testAPageOutsideOfTheIssueAndALongNoteAreRefused(): void
    {
        foreach ([0, 61] as $page) {
            $refusal = $this->assertJsonResponse($this->put($page), 422);
            self::assertSame("The issue has no page $page.", $refusal['error']['message']);
        }
        $longest = str_repeat('å', PageMark::MAX_NOTE_LENGTH);
        self::assertSame($longest, $this->bookmark(1, ['note' => $longest])['note']);
        self::assertSame(422, $this->put(2, ['note' => $longest . 'å'])->getStatusCode());
        self::assertSame(422, $this->put(2, ['note' => 12])->getStatusCode());
        self::assertSame([1], array_column($this->marks(), 'page'));
    }

    public function testAMarkPastTheEndOfAShorterFileCanBeSeenNotedAndRemoved(): void
    {
        $mark = $this->bookmark(40, ['note' => 'Krydsord']);
        $this->removeFilesOf($this->issue);
        $this->copy($this->issue, 'shorter.pdf', pages: 30);

        self::assertSame([$mark], $this->marks());
        self::assertSame(30, $this->everywhere()['data'][0]['issue']['pageCount']);
        self::assertSame([$mark['publicId'], 'Løst'], [$this->bookmark(40, ['note' => 'Løst'])['publicId'], $this->marks()[0]['note']]);
        self::assertSame(422, $this->put(41)->getStatusCode());
        self::assertSame(204, $this->remove(40));
        self::assertSame([], $this->marks());
        self::assertSame(422, $this->put(40)->getStatusCode());
    }

    public function testAnIssueWhosePagesCannotBeReadKeepsItsMarksAndTakesNoOthers(): void
    {
        $mark = $this->bookmark(40);
        $this->removeFilesOf($this->issue);
        $this->copy($this->issue, 'locked.pdf', condition: CopyCondition::Encrypted);

        $refusal = $this->assertJsonResponse($this->put(1), 409);

        self::assertSame('encrypted', $refusal['error']['details']['reason']);
        self::assertSame([$mark], $this->marks());
        self::assertSame(204, $this->remove(40));
    }

    public function testAFullIssueTakesNoOtherBookmarkAndStillANote(): void
    {
        $this->bookmark(1);
        $this->connection()->executeStatement(
            <<<'SQL'
                INSERT INTO page_marks (id, public_id, user_id, issue_id, page, created_at, updated_at)
                SELECT gen_random_uuid(), lpad(CAST(number AS text), 21, '0'), user_id, issue_id, 1000 + number, created_at, updated_at
                FROM page_marks, generate_series(1, CAST(:others AS integer)) AS number
                SQL,
            ['others' => PageMark::MAX_PER_ISSUE - 1],
        );

        $refusal = $this->assertJsonResponse($this->put(2), 409);

        self::assertSame('too_many_marks', $refusal['error']['details']['reason']);
        self::assertSame('Sidste plads', $this->bookmark(1, ['note' => 'Sidste plads'])['note']);
        $this->remove(1001);
        self::assertSame(2, $this->bookmark(2)['page']);
        self::assertCount(PageMark::MAX_PER_ISSUE, $this->marks());
    }

    public function testMarksOfALibraryThatIsClosedToTheMemberReturnWithTheAccess(): void
    {
        $mark = $this->bookmark(40);
        $this->library($this->member);
        $access = static::getContainer()->get(LibraryAccessPortInterface::class);
        $member = Uuid::fromString($this->member->getId()->toString());

        $access->revoke($member, $this->library->getId());

        self::assertSame([], $this->everywhere()['data']);
        foreach ([['GET', '/marks'], ['DELETE', '/bookmarks/40']] as [$method, $path]) {
            self::assertSame(404, $this->authenticatedRequest($method, $this->path() . $path, $this->member)->getStatusCode(), "$method $path");
        }
        self::assertSame([404, 404], [$this->put(40)->getStatusCode(), $this->put(41)->getStatusCode()]);

        $access->grant($member, $this->library->getId());

        self::assertSame([$mark], $this->marks());
        self::assertSame([$mark['publicId']], array_column($this->everywhere()['data'], 'publicId'));
    }

    public function testMarksOfAnIssueWhoseFilesAreGoneWaitForThem(): void
    {
        $this->bookmark(40);
        $this->removeFilesOf($this->issue);

        self::assertSame(0, $this->everywhere()['meta']['total']);
        self::assertSame(404, $this->authenticatedRequest('GET', $this->path() . '/marks', $this->member)->getStatusCode());

        $this->connection()->executeStatement('UPDATE library_file_index SET available = TRUE');

        self::assertCount(1, $this->marks());
        self::assertCount(1, $this->everywhere()['data']);
    }

    public function testTheListOfAllMarksHasTheLastChangedFirstWithTheirIssues(): void
    {
        $older = $this->issue($this->weekly, 'Sample.Weekly.Week.51.2026.pdf', pages: 40);
        $this->bookmark(3);
        $this->bookmark(5, issue: $older);
        $this->bookmark(7);
        $this->bookmark(3, ['note' => 'Nyeste']);

        $first = $this->everywhere('?limit=2');
        $second = $this->everywhere('?limit=2&page=2');

        self::assertSame(['current_page' => 1, 'last_page' => 2, 'per_page' => 2, 'total' => 3], $first['meta']);
        self::assertSame([3, 7, 5], array_column([...$first['data'], ...$second['data']], 'page'));
        self::assertEquals(
            [
                'publicId' => $older->getPublicId()->toString(),
                'publication' => ['publicId' => $this->weekly->getState()->publicId->toString(), 'title' => 'Sample Weekly'],
                'designation' => ['date' => null, 'week' => 51, 'number' => null, 'year' => 2026],
                'coverUrl' => null,
                'pageCount' => 40,
            ],
            $second['data'][0]['issue'],
        );
    }

    public function testTheFilterFindsWordsOfTheNoteInAnyCase(): void
    {
        $this->bookmark(1, ['note' => 'Interview med Ghita Nørby']);
        $this->bookmark(2, ['note' => 'Ove Sprogøe, 100 % interview']);
        $this->bookmark(3);

        foreach (['' => [3, 2, 1], 'INTERVIEW' => [2, 1], 'nØRby' => [1], 'nørby interview' => [1], '100 %' => [2], '%' => [2], '_' => [], 'krydsord' => []] as $query => $pages) {
            $found = $this->everywhere('?q=' . rawurlencode($query));
            self::assertSame($pages, array_column($found['data'], 'page'), $query);
            self::assertSame(count($pages), $found['meta']['total']);
        }
        self::assertSame(400, $this->authenticatedRequest('GET', '/api/user/reading-marks?q=' . str_repeat('a', 201), $this->member)->getStatusCode());
        self::assertSame(400, $this->authenticatedRequest('GET', '/api/user/reading-marks?limit=101', $this->member)->getStatusCode());
    }

    public function testJoinedIssuesKeepEveryMarkAndBothNotesOfOnePage(): void
    {
        $administrator = $this->createAdminUser();
        $joined = $this->issue($this->weekly, 'Sample.Weekly.19.December.2026.pdf', pages: 60);
        $only = $this->createTestUser();
        static::getContainer()->get(LibraryAccessPortInterface::class)->grant(Uuid::fromString($only->getId()->toString()), $this->library->getId());
        $long = str_repeat('a', PageMark::MAX_NOTE_LENGTH);
        $this->bookmark(10, ['note' => $long]);
        $kept = $this->bookmark(20, ['note' => 'Ældst her']);
        $this->bookmark(30, ['note' => 'Den samme']);
        $this->bookmark(40);
        $this->bookmark(50, ['note' => 'Kun her']);
        foreach ([10 => ['note' => 'nyere'], 20 => ['note' => 'Ældst der'], 30 => ['note' => 'Den samme'], 40 => ['note' => 'Kun der'], 50 => [], 60 => []] as $page => $body) {
            $this->bookmark($page, $body, $joined);
        }
        $this->bookmark(5, [], $joined, $only);
        $this->connection()->executeStatement("UPDATE page_marks SET updated_at = updated_at - interval '1 day' WHERE note = 'Ældst der'");

        $this->send('POST', '/api/admin/reading/issues/' . $this->issue->getPublicId()->toString() . '/join', $administrator, ['issue' => $joined->getPublicId()->toString()]);

        $marks = $this->marks();
        self::assertSame(
            [10 => "$long\n\nnyere", 20 => "Ældst der\n\nÆldst her", 30 => 'Den samme', 40 => 'Kun der', 50 => 'Kun her', 60 => null],
            array_column($marks, 'note', 'page'),
        );
        self::assertSame($kept['publicId'], $marks[1]['publicId']);
        self::assertSame([5], array_column($this->read($this->path() . '/marks', $only), 'page'));
        self::assertSame(7, $this->connection()->fetchOne('SELECT count(*) FROM page_marks'));
        self::assertSame("$long\n\nnyere", $this->bookmark(10)['note'], 'A longer note stays until the member writes another one.');
    }

    public function testAChangeOfAMarkIsAnnouncedToItsMemberAlone(): void
    {
        $announced = fn (): array => $this->connection()->fetchAllNumeric('DELETE FROM query_change_inbox RETURNING family, scope_kind, scope_id');
        $announced();
        $expected = [['activity', 'user', $this->member->getId()->toString()]];

        $this->bookmark(40);
        self::assertSame($expected, $announced());
        $this->bookmark(40, ['note' => 'Ny note']);
        self::assertSame($expected, $announced());
        $this->bookmark(40);
        self::assertSame([], $announced(), 'Nothing changed.');
        $this->remove(40);
        self::assertSame($expected, $announced());
    }

    public function testNobodyMarksWithoutAnAccountOrInAnUnknownIssue(): void
    {
        foreach ([['GET', $this->path() . '/marks'], ['PUT', $this->path() . '/bookmarks/1'], ['DELETE', $this->path() . '/bookmarks/1'], ['GET', '/api/user/reading-marks']] as [$method, $path]) {
            self::assertSame(401, $this->anonymousRequest($method, $path)->getStatusCode(), "$method $path");
        }
        self::assertSame(404, $this->authenticatedRequest('GET', '/api/reading/issues/' . new PublicId()->toString() . '/marks', $this->member)->getStatusCode());
    }

    /**
     * @param array{note?: string|null} $body
     *
     * @return array<string, mixed>
     */
    private function bookmark(int $page, array $body = [], ?Issue $issue = null, ?User $member = null): array
    {
        return $this->assertJsonResponse($this->put($page, $body, $issue, $member), 200, 'data')['data'];
    }

    /** @param array{note?: mixed} $body */
    private function put(int $page, array $body = [], ?Issue $issue = null, ?User $member = null): Response
    {
        $this->client->request('PUT', $this->path($issue) . "/bookmarks/$page", [], [], [
            'CONTENT_TYPE' => 'application/json',
            BaanderHeader::TestUserId->serverKey() => ($member ?? $this->member)->getId()->toString(),
        ], json_encode((object) $body, JSON_THROW_ON_ERROR));

        return $this->client->getResponse();
    }

    private function remove(int $page): int
    {
        return $this->authenticatedRequest('DELETE', $this->path() . "/bookmarks/$page", $this->member)->getStatusCode();
    }

    /** @return list<array<string, mixed>> */
    private function marks(): array
    {
        return $this->read($this->path() . '/marks', $this->member);
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    private function everywhere(string $query = ''): array
    {
        $answer = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/reading-marks' . $query, $this->member), 200, 'data');

        return ['data' => $answer['data'], 'meta' => $answer['meta']];
    }

    private function path(?Issue $issue = null): string
    {
        return '/api/reading/issues/' . ($issue ?? $this->issue)->getPublicId()->toString();
    }
}
