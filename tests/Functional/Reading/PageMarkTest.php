<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\MarkText;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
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

        self::assertSame(['publicId', 'kind', 'page', 'note', 'text', 'color', 'lines', 'createdAt', 'updatedAt'], array_keys($mark));
        self::assertSame(['bookmark', 40, null, null, null, null], [$mark['kind'], $mark['page'], $mark['note'], $mark['text'], $mark['color'], $mark['lines']]);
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
        $longest = str_repeat('å', MarkText::MAX_NOTE_LENGTH);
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
            ['others' => MarkText::MAX_MARKS - 1],
        );

        $refusal = $this->assertJsonResponse($this->put(2), 409);

        self::assertSame('too_many_marks', $refusal['error']['details']['reason']);
        self::assertSame('Sidste plads', $this->bookmark(1, ['note' => 'Sidste plads'])['note']);
        $this->remove(1001);
        self::assertSame(2, $this->bookmark(2)['page']);
        self::assertCount(MarkText::MAX_MARKS, $this->marks());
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
                'publication' => ['publicId' => $this->weekly->getState()->publicId->toString(), 'title' => 'Sample Weekly', 'rightToLeft' => false, 'language' => null],
                'kind' => 'magazine',
                'designation' => ['date' => null, 'week' => 51, 'number' => null, 'year' => 2026, 'name' => null],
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
        $long = str_repeat('a', MarkText::MAX_NOTE_LENGTH);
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

    public function testAHighlightKeepsItsPassageBesideTheBookmarkOfThePage(): void
    {
        $administrator = $this->createAdminUser();
        $bookmark = $this->bookmark(40);

        $highlight = $this->highlight(['note' => " Til Ghita\r\n", 'text' => "grøn\0 energi "]);
        $second = $this->highlight(['color' => 'pink']);

        self::assertEquals(
            ['kind' => 'highlight', 'page' => 40, 'note' => 'Til Ghita', 'text' => 'grøn energi', 'color' => 'yellow', 'lines' => [[1000, 2000, 5000, 2200], [1000, 2300, 3000, 2500]]],
            array_diff_key($highlight, ['publicId' => 0, 'createdAt' => 0, 'updatedAt' => 0]),
        );
        self::assertEquals([$bookmark, $highlight, $second], $this->marks());
        self::assertSame([], $this->read($this->path() . '/marks', $administrator));
        self::assertSame(204, $this->remove(40));
        self::assertEquals([$highlight, $second], $this->marks(), 'The route of bookmarks leaves highlights alone.');
        self::assertNotSame($highlight['publicId'], $this->bookmark(40, ['note' => 'Ny'])['publicId']);
        self::assertSame(['Ny', 'Til Ghita', null], array_column([$this->marks()[2], ...array_slice($this->marks(), 0, 2)], 'note'));
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('refusedHighlights')]
    public function testAHighlightOutOfItsBoundsIsRefused(array $change): void
    {
        self::assertSame(422, $this->postHighlight($change)->getStatusCode());
        self::assertSame([], $this->marks());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedHighlights(): iterable
    {
        yield 'page 0' => [['page' => 0]];
        yield 'a page past the end' => [['page' => 61]];
        yield 'an unknown color' => [['color' => 'red']];
        yield 'no text' => [['text' => " \n\0"]];
        yield 'a text that is too long' => [['text' => str_repeat('å', 4001)]];
        yield 'a note that is too long' => [['note' => str_repeat('å', 2001)]];
        yield 'no line' => [['lines' => []]];
        yield '201 lines' => [['lines' => array_fill(0, 201, [1, 2, 3, 4])]];
        yield 'three edges' => [['lines' => [[1, 2, 3]]]];
        yield 'an edge outside of the page' => [['lines' => [[1, 2, 10001, 4]]]];
        yield 'an edge before the page' => [['lines' => [[-1, 2, 3, 4]]]];
        yield 'edges in the wrong order' => [['lines' => [[3, 2, 1, 4]]]];
        yield 'a box without height' => [['lines' => [[1, 2, 3, 2]]]];
        yield 'an edge that is no whole number' => [['lines' => [[1, 2, 3.5, 4]]]];
        yield 'an edge that is a text' => [['lines' => [[1, 2, '3', 4]]]];
        yield 'a line that is a text' => [['lines' => ['1234']]];
    }

    public function testTheLimitsThemselvesAreAccepted(): void
    {
        $highlight = $this->highlight(['page' => 60, 'text' => str_repeat('å', 4000), 'lines' => array_fill(0, 200, [0, 0, 10000, 10000])]);

        self::assertCount(200, $highlight['lines']);
        self::assertSame(4000, mb_strlen($highlight['text']));
    }

    public function testAFullIssueTakesNoHighlight(): void
    {
        $this->highlight();
        $this->connection()->executeStatement(
            <<<'SQL'
                INSERT INTO page_marks (id, public_id, user_id, issue_id, page, text, color, lines, created_at, updated_at)
                SELECT gen_random_uuid(), lpad(CAST(number AS text), 21, '0'), user_id, issue_id, page, text, color, lines, created_at, updated_at
                FROM page_marks, generate_series(1, CAST(:others AS integer)) AS number
                SQL,
            ['others' => MarkText::MAX_MARKS - 1],
        );

        foreach ([$this->postHighlight(), $this->put(2)] as $response) {
            self::assertSame('too_many_marks', $this->assertJsonResponse($response, 409)['error']['details']['reason']);
        }
    }

    public function testNoteAndColorOfAMarkChangeByThemselves(): void
    {
        $highlight = $this->highlight(['note' => 'Før']);
        $this->connection()->executeStatement("UPDATE page_marks SET created_at = '2026-12-01 10:00:00+00', updated_at = '2026-12-01 10:00:00+00'");
        $stored = $this->marks()[0];

        self::assertSame($stored, $this->change($highlight['publicId'], []));
        self::assertSame($stored, $this->change($highlight['publicId'], ['color' => 'yellow', 'note' => 'Før']), 'A repeated request changes nothing.');
        $pink = $this->change($highlight['publicId'], ['color' => 'pink']);
        self::assertSame(['Før', 'pink', $stored['createdAt']], [$pink['note'], $pink['color'], $pink['createdAt']]);
        self::assertGreaterThan($stored['updatedAt'], $pink['updatedAt']);
        self::assertSame(['Efter', 'pink'], array_values(array_intersect_key($this->change($highlight['publicId'], ['note' => 'Efter', 'color' => null]), ['note' => 0, 'color' => 0])));
        self::assertNull($this->change($highlight['publicId'], ['note' => ''])['note']);
        self::assertSame(422, $this->putMark($highlight['publicId'], ['color' => 'red'])->getStatusCode());
        self::assertSame(422, $this->putMark($highlight['publicId'], ['note' => str_repeat('a', 2001)])->getStatusCode());
    }

    public function testABookmarkIsChangedAndRemovedByItsIdTooAndHasNoColor(): void
    {
        $bookmark = $this->bookmark(40);

        self::assertSame('Krydsord', $this->change($bookmark['publicId'], ['note' => 'Krydsord'])['note']);
        $refusal = $this->assertJsonResponse($this->putMark($bookmark['publicId'], ['color' => 'pink']), 422);
        self::assertSame('Only a highlight has a color.', $refusal['error']['message']);
        foreach ([1, 2] as $attempt) {
            self::assertSame(204, $this->removeMark($bookmark['publicId']), "attempt $attempt");
        }
        self::assertSame([], $this->marks());
        self::assertSame(404, $this->putMark($bookmark['publicId'], ['note' => 'Væk'])->getStatusCode());
    }

    public function testAMarkOfAnotherMemberIsNeitherChangedNorRemoved(): void
    {
        $other = $this->createTestUser();
        static::getContainer()->get(LibraryAccessPortInterface::class)->grant(Uuid::fromString($other->getId()->toString()), $this->library->getId());
        $highlight = $this->highlight();

        self::assertSame(404, $this->putMark($highlight['publicId'], ['color' => 'pink'], $other)->getStatusCode());
        self::assertSame(204, $this->removeMark($highlight['publicId'], $other));

        self::assertEquals([$highlight], $this->marks());
    }

    public function testAHighlightInAClosedLibraryIsKeptAndCannotBeChanged(): void
    {
        $highlight = $this->highlight();
        $this->library($this->member);
        $access = static::getContainer()->get(LibraryAccessPortInterface::class);
        $member = Uuid::fromString($this->member->getId()->toString());

        $access->revoke($member, $this->library->getId());

        self::assertSame(404, $this->postHighlight()->getStatusCode());
        self::assertSame(404, $this->putMark($highlight['publicId'], ['color' => 'pink'])->getStatusCode());
        self::assertSame(404, $this->removeMark($highlight['publicId']));
        self::assertSame([], $this->everywhere()['data']);

        $access->grant($member, $this->library->getId());

        self::assertEquals([$highlight], $this->marks());
    }

    public function testTheFilterLooksInThePassageTooAndForPhrases(): void
    {
        $this->highlight(['page' => 1, 'text' => 'Grøn energi i Danmark', 'note' => 'til Ove']);
        $this->highlight(['page' => 2, 'text' => 'Energi, grøn og billig']);
        $this->bookmark(3, ['note' => 'grøn energi']);

        foreach (['energi' => [3, 2, 1], 'danmark ove' => [1], '"grøn energi"' => [3, 1], '“GRØN ENERGI” ove' => [1], '"ove danmark"' => [], '"grøn ener' => [3, 2, 1]] as $query => $pages) {
            self::assertSame($pages, array_column($this->everywhere('?q=' . rawurlencode($query))['data'], 'page'), $query);
        }
        self::assertSame('Grøn energi i Danmark', $this->everywhere('?q=danmark')['data'][0]['text']);
    }

    public function testJoinedIssuesKeepAllHighlightsAndTheirIds(): void
    {
        $administrator = $this->createAdminUser();
        $joined = $this->issue($this->weekly, 'Sample.Weekly.19.December.2026.pdf', pages: 60);
        $ids = [$this->highlight()['publicId'], $this->highlight(issue: $joined)['publicId'], $this->bookmark(40, [], $joined)['publicId']];

        $this->send('POST', '/api/admin/reading/issues/' . $this->issue->getPublicId()->toString() . '/join', $administrator, ['issue' => $joined->getPublicId()->toString()]);

        self::assertSame($ids, array_column($this->marks(), 'publicId'));
        self::assertSame('blue', $this->change($ids[1], ['color' => 'blue'])['color']);
    }

    public function testAChangeOfAMarkIsAnnouncedToItsMemberAlone(): void
    {
        $announced = fn (): array => $this->connection()->fetchAllNumeric('DELETE FROM query_change_inbox RETURNING family, scope_kind, scope_id');
        $announced();
        $expected = [['marks', 'user', $this->member->getId()->toString()]];

        $this->bookmark(40);
        self::assertSame($expected, $announced());
        $this->bookmark(40, ['note' => 'Ny note']);
        self::assertSame($expected, $announced());
        $this->bookmark(40);
        self::assertSame([], $announced(), 'Nothing changed.');
        $this->remove(40);
        self::assertSame($expected, $announced());
        $highlight = $this->highlight();
        self::assertSame($expected, $announced());
        $this->change($highlight['publicId'], ['color' => 'pink']);
        self::assertSame($expected, $announced());
        $this->removeMark($highlight['publicId']);
        self::assertSame($expected, $announced());
    }

    public function testNobodyMarksWithoutAnAccountOrInAnUnknownIssue(): void
    {
        foreach ([['GET', $this->path() . '/marks'], ['PUT', $this->path() . '/bookmarks/1'], ['DELETE', $this->path() . '/bookmarks/1'], ['GET', '/api/user/reading-marks'], ['POST', $this->path() . '/highlights'], ['PUT', '/api/reading/marks/' . new PublicId()->toString()], ['DELETE', '/api/reading/marks/' . new PublicId()->toString()]] as [$method, $path]) {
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
        return $this->object('PUT', $this->path($issue) . "/bookmarks/$page", $body, $member);
    }

    /**
     * Sends an object also when it is empty, where authenticatedRequest() sends no body.
     *
     * @param array<string, mixed> $body
     */
    private function object(string $method, string $path, array $body, ?User $member = null): Response
    {
        $this->client->request($method, $path, [], [], [
            'CONTENT_TYPE' => 'application/json',
            BaanderHeader::TestUserId->serverKey() => ($member ?? $this->member)->getId()->toString(),
        ], json_encode((object) $body, JSON_THROW_ON_ERROR));

        return $this->client->getResponse();
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function highlight(array $change = [], ?Issue $issue = null): array
    {
        return $this->assertJsonResponse($this->postHighlight($change, $issue), 201, 'data')['data'];
    }

    /** @param array<string, mixed> $change */
    private function postHighlight(array $change = [], ?Issue $issue = null): Response
    {
        return $this->object('POST', $this->path($issue) . '/highlights', [
            'page' => 40,
            'text' => 'grøn energi',
            'color' => 'yellow',
            'lines' => [[1000, 2000, 5000, 2200], [1000, 2300, 3000, 2500]],
            ...$change,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function change(string $mark, array $body): array
    {
        return $this->assertJsonResponse($this->putMark($mark, $body), 200, 'data')['data'];
    }

    /** @param array<string, mixed> $body */
    private function putMark(string $mark, array $body, ?User $member = null): Response
    {
        return $this->object('PUT', '/api/reading/marks/' . $mark, $body, $member);
    }

    private function removeMark(string $mark, ?User $member = null): int
    {
        return $this->authenticatedRequest('DELETE', '/api/reading/marks/' . $mark, $member ?? $this->member)->getStatusCode();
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
