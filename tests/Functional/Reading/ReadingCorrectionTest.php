<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Reading\Application\Message\FindLanguagesMessage;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\StatedIssue;
use App\Shared\Application\Http\BaanderHeader;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** The administrator's routes under /api/admin/reading and the `app:reading:*` commands run the same use cases. */
final class ReadingCorrectionTest extends TestCase
{
    use BuildsReadingLibrary;

    private User $administrator;
    private Library $library;
    private Publication $weekly;
    private Issue $issue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->administrator = $this->createAdminUser();
        $this->library = $this->library();
        $this->weekly = $this->publication($this->library, 'Sample Weekly');
        $this->issue = $this->issue($this->weekly, 'Sample.Weekly.Week.52.2026.pdf');
    }

    public function testMembersCannotCorrectAnything(): void
    {
        $member = $this->createTestUser();
        foreach ([
            ['PATCH', '/publications/' . $this->weekly->getState()->publicId->toString(), ['title' => 'Mine']],
            ['PATCH', '/issues/' . $this->id($this->issue), ['week' => 51]],
            ['POST', '/issues/' . $this->id($this->issue) . '/join', ['issue' => $this->id($this->issue)]],
            ['POST', '/issues/' . $this->id($this->issue) . '/separate', ['copy' => $this->id($this->issue)]],
            ['GET', '/review', []],
        ] as [$method, $path, $body]) {
            self::assertSame(403, $this->authenticatedRequest($method, '/api/admin/reading' . $path, $member, $body)->getStatusCode(), "$method $path");
        }
    }

    public function testRenamingATitle(): void
    {
        $path = '/api/admin/reading/publications/' . $this->weekly->getState()->publicId->toString();

        self::assertSame('Prøveugen', $this->send('PATCH', $path, $this->administrator, ['title' => ' Prøveugen '])['title']);
        self::assertSame(422, $this->authenticatedRequest('PATCH', $path, $this->administrator, ['title' => '  '])->getStatusCode());
        self::assertSame(Command::INVALID, $this->console('app:reading:publication:rename', ['publication' => $this->weekly->getState()->publicId->toString(), 'title' => ' '])->getStatusCode());
        $renamed = $this->json('app:reading:publication:rename', ['publication' => $this->weekly->getState()->publicId->toString(), 'title' => 'Sample Week']);
        self::assertSame('Sample Week', $renamed['title']);
        self::assertSame('Sample Week', $this->publications()->findByTitleKey($this->library->getId(), $this->weekly->getTitleKey())?->getTitle(), 'Files with the old name still belong to it.');
    }

    public function testSettingTheDirectionOfATitle(): void
    {
        $id = $this->weekly->getState()->publicId->toString();
        $path = '/api/admin/reading/publications/' . $id;

        $turned = $this->send('PATCH', $path, $this->administrator, ['rightToLeft' => true]);
        self::assertSame(['Sample Weekly', true], [$turned['title'], $turned['rightToLeft']]);
        $state = $this->publications()->find($this->weekly->getId())?->getState();
        self::assertSame([false, true], [$state?->titleLocked, $state?->directionLocked]);
        self::assertSame(['Prøveugen', false], array_values(array_intersect_key($this->send('PATCH', $path, $this->administrator, ['title' => 'Prøveugen', 'rightToLeft' => false]), ['title' => 0, 'rightToLeft' => 0])));
        foreach ([['title' => null], ['rightToLeft' => 'yes'], ['title' => ' ', 'rightToLeft' => true]] as $body) {
            self::assertSame(422, $this->authenticatedRequest('PATCH', $path, $this->administrator, $body)->getStatusCode(), json_encode($body, JSON_THROW_ON_ERROR));
        }

        self::assertTrue($this->json('app:reading:publication:rename', ['publication' => $id, '--right-to-left' => true])['rightToLeft']);
        $console = $this->console('app:reading:publication:rename', ['publication' => $id, 'title' => 'Sample Week', '--left-to-right' => true]);
        self::assertStringContainsString('"Sample Week" is now read from left to right.', $console->getDisplay());
        self::assertSame(Command::INVALID, $this->console('app:reading:publication:rename', ['publication' => $id])->getStatusCode());
        self::assertSame(Command::INVALID, $this->console('app:reading:publication:rename', ['publication' => $id, '--left-to-right' => true, '--right-to-left' => true])->getStatusCode());
    }

    public function testSettingTheLanguageOfATitleAndGivingItBack(): void
    {
        $id = $this->weekly->getState()->publicId->toString();
        $path = '/api/admin/reading/publications/' . $id;
        self::assertNull($this->send('PATCH', $path, $this->administrator, ['title' => 'Prøveugen'])['language']);

        $corrected = $this->send('PATCH', $path, $this->administrator, ['language' => 'no']);
        self::assertSame(['Prøveugen', 'no'], [$corrected['title'], $corrected['language']]);
        self::assertSame('no', $corrected['latestIssue']['publication']['language']);
        self::assertSame('no', $this->send('PATCH', $path, $this->administrator, ['rightToLeft' => true])['language'], 'What is left out stays.');
        foreach (['xx', 'dan', 'DA', 'da-DK', ' ', 'dansk', 5] as $language) {
            self::assertSame(422, $this->authenticatedRequest('PATCH', $path, $this->administrator, ['language' => $language])->getStatusCode(), json_encode($language, JSON_THROW_ON_ERROR));
        }
        self::assertSame(0, $this->languageRounds());

        self::assertNull($this->send('PATCH', $path, $this->administrator, ['language' => ''])['language']);
        self::assertSame(1, $this->languageRounds(), 'The server looks for it again.');

        self::assertSame('is', $this->json('app:reading:publication:rename', ['publication' => $id, '--language' => 'is'])['language'], 'The server cannot find this one.');
        self::assertMatchesRegularExpression('/Language\s+is/', $this->console('app:reading:list', ['--issue' => $this->id($this->issue)])->getDisplay());
        $console = $this->console('app:reading:publication:rename', ['publication' => $id, '--language' => 'da']);
        self::assertStringContainsString('The language of "Prøveugen" is now Danish.', $console->getDisplay());
        self::assertSame(Command::INVALID, $this->console('app:reading:publication:rename', ['publication' => $id, '--language' => 'xx'])->getStatusCode());
        self::assertNull($this->json('app:reading:publication:rename', ['publication' => $id, '--language' => ''])['language']);
    }

    public function testNamingTheStoryOfAComic(): void
    {
        $comic = $this->issue($this->publication($this->library, 'Sofus'), 'Sofus 05 - Den blå lygte (1979).cbz');
        $path = '/api/admin/reading/issues/' . $this->id($comic);
        $designation = ['date' => null, 'week' => null, 'number' => 6, 'year' => 1979, 'name' => 'Den blå lygte'];

        self::assertSame($designation, $this->send('PATCH', $path, $this->administrator, ['number' => 6])['designation'], 'The name stays.');
        self::assertSame([...$designation, 'name' => 'Tors brudefærd'], $this->send('PATCH', $path, $this->administrator, ['name' => ' Tors brudefærd '])['designation']);
        self::assertSame('Tors brudefærd', $this->publications()->findIssue($comic->getId())?->getDesignation()->name);
        self::assertSame('Ulven er løs', $this->json('app:reading:issue:correct', ['issue' => $this->id($comic), '--name' => 'Ulven er løs'])['designation']['name']);
        $table = $this->console('app:reading:list', ['--issue' => $this->id($comic)])->getDisplay();
        self::assertMatchesRegularExpression('/Issue\s+no\. 6 of 1979, Ulven er løs/', $table);
        self::assertMatchesRegularExpression('/Kind\s+comic/', $table);
        self::assertNull($this->send('PATCH', $path, $this->administrator, ['name' => null])['designation']['name']);
        foreach ([['name' => ' '], ['name' => "\u{3000}\u{2003}"], ['name' => "Tors\0hat"], ['name' => str_repeat('a', 501)], ['name' => 5]] as $body) {
            self::assertSame(422, $this->authenticatedRequest('PATCH', $path, $this->administrator, $body)->getStatusCode(), json_encode($body, JSON_THROW_ON_ERROR));
        }
        self::assertSame(Command::INVALID, $this->console('app:reading:issue:correct', ['issue' => $this->id($comic), '--name' => "\u{3000}"])->getStatusCode());
    }

    public function testATitleNeedsAVisibleNameWithoutControlCharacters(): void
    {
        foreach (["\u{3000}\u{2003}", "\u{200B}", "Sample\0Tales"] as $title) {
            $rename = $this->authenticatedRequest('PATCH', '/api/admin/reading/publications/' . $this->weekly->getState()->publicId->toString(), $this->administrator, ['title' => $title]);
            $move = $this->authenticatedRequest('PATCH', '/api/admin/reading/issues/' . $this->id($this->issue), $this->administrator, ['newPublicationTitle' => $title]);
            self::assertSame([422, 422], [$rename->getStatusCode(), $move->getStatusCode()], json_encode($title, JSON_THROW_ON_ERROR));
        }
    }

    public function testAMovedComicTurnsItsNewTitle(): void
    {
        $manga = $this->issue($this->publication($this->library, 'Smaple Tales'), 'Smaple Tales v01.cbz', stated: new StatedIssue(rightToLeft: true));

        $moved = $this->send('PATCH', '/api/admin/reading/issues/' . $this->id($manga), $this->administrator, ['newPublicationTitle' => 'Sample Tales']);

        self::assertSame(['Sample Tales', true], [$moved['publication']['title'], $moved['publication']['rightToLeft']]);
    }

    public function testCorrectingADesignationChangesTheGivenFieldsOnly(): void
    {
        $path = '/api/admin/reading/issues/' . $this->id($this->issue);

        self::assertSame(
            ['date' => '2026-12-19', 'week' => 52, 'number' => null, 'year' => 2026, 'name' => null],
            $this->send('PATCH', $path, $this->administrator, ['date' => '2026-12-19'])['designation'],
        );
        self::assertSame(
            ['date' => '2026-12', 'week' => null, 'number' => 398, 'year' => 2026, 'name' => null],
            $this->send('PATCH', $path, $this->administrator, ['date' => '2026-12', 'week' => null, 'number' => 398, 'year' => null])['designation'],
        );
        self::assertSame(
            ['date' => null, 'week' => 51, 'number' => 398, 'year' => 2026, 'name' => null],
            $this->json('app:reading:issue:correct', ['issue' => $this->id($this->issue), '--week' => '51', '--year' => '2026', '--date' => ''])['designation'],
        );
        foreach ([['week' => 54], ['date' => '2026-02-30'], ['date' => 'soon'], ['number' => -1], ['year' => 26], ['week' => '51'], ['year' => null]] as $body) {
            self::assertSame(422, $this->authenticatedRequest('PATCH', $path, $this->administrator, $body)->getStatusCode(), json_encode($body, JSON_THROW_ON_ERROR));
        }
        self::assertSame(Command::INVALID, $this->console('app:reading:issue:correct', ['issue' => $this->id($this->issue), '--week' => '54'])->getStatusCode());
        self::assertSame(Command::INVALID, $this->console('app:reading:issue:correct', ['issue' => $this->id($this->issue)])->getStatusCode());
    }

    public function testMovingAnIssueWithinItsLibrary(): void
    {
        $daily = $this->publication($this->library, 'Another Daily');
        $path = '/api/admin/reading/issues/' . $this->id($this->issue);

        self::assertSame('Another Daily', $this->send('PATCH', $path, $this->administrator, ['publication' => $daily->getState()->publicId->toString()])['publication']['title']);
        self::assertSame('Prøvebladet', $this->send('PATCH', $path, $this->administrator, ['newPublicationTitle' => 'Prøvebladet'])['publication']['title']);
        self::assertNotNull($this->publications()->findByTitleKey($this->library->getId(), 'proevebladet'));
        self::assertSame('Sample Weekly', $this->json('app:reading:issue:move', ['issue' => $this->id($this->issue), '--new-title' => 'SAMPLE.WEEKLY'])['publication']['title'], 'A new title with the name of an existing one is that one.');
        self::assertSame(422, $this->authenticatedRequest('PATCH', $path, $this->administrator, ['publication' => $daily->getState()->publicId->toString(), 'newPublicationTitle' => 'Both'])->getStatusCode());
        self::assertSame(422, $this->authenticatedRequest('PATCH', $path, $this->administrator, ['newPublicationTitle' => ' '])->getStatusCode());
        self::assertSame(Command::INVALID, $this->console('app:reading:issue:move', ['issue' => $this->id($this->issue)])->getStatusCode());
        self::assertFalse($this->publications()->findIssue($this->issue->getId())?->getState()->designationLocked, 'A move leaves the designation to the file names.');
    }

    public function testAnIssueCannotMoveToATitleOfAnotherLibrary(): void
    {
        $foreign = $this->publication($this->library(), 'Foreign Weekly')->getState()->publicId->toString();

        $response = $this->authenticatedRequest('PATCH', '/api/admin/reading/issues/' . $this->id($this->issue), $this->administrator, ['publication' => $foreign]);

        self::assertSame(422, $response->getStatusCode());
        $console = $this->console('app:reading:issue:move', ['issue' => $this->id($this->issue), 'publication' => $foreign]);
        self::assertSame(Command::INVALID, $console->getStatusCode());
        self::assertStringContainsString('An issue stays in its library', preg_replace('/\s+/', ' ', $console->getErrorOutput()) ?? '');
        self::assertTrue($this->publications()->findIssue($this->issue->getId())?->getPublicationId()->equals($this->weekly->getId()));
    }

    public function testJoiningTwoIssuesMovesFilesAndKeepsTheLaterPositionOfEachMember(): void
    {
        [$both, $later, $onlyJoined] = [$this->createTestUser(), $this->createTestUser(), $this->createTestUser()];
        $joined = $this->issue($this->weekly, 'Sample.Weekly.19.December.2026.pdf');
        $this->position($both, $this->issue, 5, '2026-12-20 10:00:00+00', null);
        $this->position($both, $joined, 2, '2026-12-21 10:00:00+00', null);
        $this->position($later, $this->issue, 3, '2026-12-21 10:00:00+00', null);
        $this->position($later, $joined, null, '2026-12-20 10:00:00+00', '2026-12-20 10:00:00+00');
        $this->position($onlyJoined, $joined, 2, '2026-12-20 10:00:00+00', null);

        $answer = $this->send('POST', '/api/admin/reading/issues/' . $this->id($this->issue) . '/join', $this->administrator, ['issue' => $this->id($joined)]);

        self::assertSame(['date' => '2026-12-19', 'week' => 52, 'number' => null, 'year' => 2026, 'name' => null], $answer['designation']);
        self::assertCount(2, $answer['copies']);
        self::assertNull($this->publications()->findIssue($joined->getId()));
        self::assertSame(
            [
                [$both->getId()->toString(), 2, null],
                [$later->getId()->toString(), 3, '2026-12-20 10:00:00+00'],
                [$onlyJoined->getId()->toString(), 2, null],
            ],
            self::sorted($this->connection()->fetchAllNumeric('SELECT user_id, page, read_at FROM reading_positions WHERE issue_id = ?', [$this->issue->getId()->toString()]), [$both, $later, $onlyJoined]),
        );
    }

    public function testACorrectedDesignationStaysWhenAnotherIssueJoins(): void
    {
        $joined = $this->issue($this->weekly, 'Sample.Weekly.19.December.2026.pdf');
        $this->send('PATCH', '/api/admin/reading/issues/' . $this->id($this->issue), $this->administrator, ['week' => 51]);

        $console = $this->console('app:reading:issue:join', ['issue' => $this->id($this->issue), 'joined' => $this->id($joined)]);
        self::assertSame(Command::INVALID, $console->getStatusCode(), 'It asks first.');
        $answer = $this->json('app:reading:issue:join', ['issue' => $this->id($this->issue), 'joined' => $this->id($joined), '--force' => true]);

        self::assertSame(['date' => null, 'week' => 51, 'number' => null, 'year' => 2026, 'name' => null], $answer['designation']);
    }

    public function testIssuesThatCannotBeJoined(): void
    {
        $foreign = $this->issue($this->publication($this->library(), 'Foreign Weekly'), 'Foreign.Weekly.Week.52.2026.pdf');
        $path = '/api/admin/reading/issues/' . $this->id($this->issue) . '/join';

        self::assertSame(422, $this->authenticatedRequest('POST', $path, $this->administrator, ['issue' => $this->id($this->issue)])->getStatusCode());
        self::assertSame(422, $this->authenticatedRequest('POST', $path, $this->administrator, ['issue' => $this->id($foreign)])->getStatusCode());
        $comic = $this->issue($this->weekly, 'Sample Weekly 52 (2026).cbz');
        $refusal = $this->assertJsonResponse($this->authenticatedRequest('POST', $path, $this->administrator, ['issue' => $this->id($comic)]), 422);
        self::assertStringContainsString('A comic and a magazine cannot be one issue.', json_encode($refusal, JSON_THROW_ON_ERROR));
        self::assertSame(422, $this->authenticatedRequest('POST', $path, $this->administrator, ['issue' => ''])->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('POST', $path, $this->administrator, ['issue' => str_repeat('a', 21)])->getStatusCode());
        self::assertSame(Command::FAILURE, $this->console('app:reading:issue:join', ['issue' => $this->id($this->issue), 'joined' => str_repeat('a', 21), '--force' => true])->getStatusCode());
    }

    public function testSeparatingACopy(): void
    {
        $wrong = $this->copy($this->issue, 'Sample.Weekly.19.December.2026.pdf');
        $path = '/api/admin/reading/issues/' . $this->id($this->issue) . '/separate';

        $separated = $this->send('POST', $path, $this->administrator, ['copy' => $wrong->getPublicId()->toString()]);

        self::assertNotSame($this->id($this->issue), $separated['publicId']);
        self::assertSame('Sample Weekly', $separated['publication']['title']);
        self::assertSame(['date' => '2026-12-19', 'week' => null, 'number' => null, 'year' => 2026, 'name' => null], $separated['designation']);
        self::assertSame([$wrong->getPublicId()->toString()], array_column($separated['copies'], 'publicId'));

        $last = $this->publications()->findCopiesOfIssue($this->issue->getId())[0]->getPublicId()->toString();
        self::assertSame(409, $this->authenticatedRequest('POST', $path, $this->administrator, ['copy' => $last])->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('POST', $path, $this->administrator, ['copy' => $wrong->getPublicId()->toString()])->getStatusCode(), 'It belongs to another issue now.');
        self::assertSame(Command::FAILURE, $this->console('app:reading:issue:separate', ['issue' => $this->id($this->issue), 'copy' => $last])->getStatusCode());
    }

    public function testASeparatedFileKeepsTheKindAndWhatItSaysOfItself(): void
    {
        $comic = $this->issue($this->publication($this->library, 'Sample Tales'), 'Sample Tales 012.cbz');
        $wrong = $this->copy($comic, 'smpl013.cbz', stated: new StatedIssue('Sample Tales', '13', name: 'The Return'));

        $separated = $this->send('POST', '/api/admin/reading/issues/' . $this->id($comic) . '/separate', $this->administrator, ['copy' => $wrong->getPublicId()->toString()]);

        self::assertSame('comic', $separated['kind']);
        self::assertSame(['date' => null, 'week' => null, 'number' => 13, 'year' => null, 'name' => 'The Return'], $separated['designation']);
    }

    public function testTheReviewListsFilesThatNeedALook(): void
    {
        $nameless = $this->issue($this->publication($this->library, 'Collected Essays'), 'Collected Essays.pdf');
        $damaged = $this->publications()->findCopiesOfIssue($this->issue->getId())[0];
        $this->connection()->executeStatement("UPDATE issue_copies SET condition = 'damaged', page_count = 0, page_sizes = '[]' WHERE id = ?", [$damaged->getId()->toString()]);
        $gone = $this->issue($this->publication($this->library, 'Lost Title'), 'Lost.pdf');
        $this->removeFilesOf($gone);
        $tales = $this->publication($this->library, 'Sample Tales');
        $this->issue($tales, 'Collected Tales.cbz');
        $this->issue($tales, 'a.cbz', stated: new StatedIssue('Sample Tales', name: 'The Return'));
        $half = $this->issue($this->publication($this->library, 'Half Weekly'), 'Half.Weekly.Week.51.2026.pdf');
        $this->connection()->executeStatement('UPDATE issue_copies SET fully_read = FALSE WHERE issue_id = ?', [$half->getId()->toString()]);

        $reviews = $this->reviews($this->read('/api/admin/reading/review?limit=100', $this->administrator));

        self::assertSame([
            ['Collected Essays.pdf', 'no_issue_in_name', 'readable'],
            ['Half.Weekly.Week.51.2026.pdf', 'incomplete', 'readable'],
            ['Collected Tales.cbz', 'no_issue_in_name', 'readable'],
            ['Sample.Weekly.Week.52.2026.pdf', 'damaged', 'damaged'],
        ], $reviews);
        self::assertSame($reviews, $this->reviews($this->json('app:reading:review', ['--limit' => '100'])));

        // The web app sends the changed fields alone, so a form saved as it was sends none.
        $this->client->request('PATCH', '/api/admin/reading/issues/' . $this->id($nameless), server: [
            'CONTENT_TYPE' => 'application/json',
            BaanderHeader::TestUserId->serverKey() => $this->administrator->getId()->toString(),
        ], content: '{}');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $confirmed = $this->issue($this->publication($this->library, 'More Essays'), 'More Essays.pdf');
        $this->json('app:reading:issue:correct', ['issue' => $this->id($confirmed), '--none' => true]);
        self::assertSame(
            [['Half.Weekly.Week.51.2026.pdf', 'incomplete', 'readable'], ['Collected Tales.cbz', 'no_issue_in_name', 'readable'], ['Sample.Weekly.Week.52.2026.pdf', 'damaged', 'damaged']],
            $this->reviews($this->read('/api/admin/reading/review?limit=100', $this->administrator)),
            'An administrator confirmed that the files have no issue.',
        );
    }

    public function testTheConsoleListsWhatTheApiLists(): void
    {
        $library = $this->library->getPublicId()->toString();
        $weekly = $this->weekly->getState()->publicId->toString();

        self::assertSame($this->read('/api/reading/publications?library=' . $library, $this->administrator), $this->json('app:reading:list', ['--library' => $library]));
        self::assertSame($this->read("/api/reading/publications/$weekly/issues", $this->administrator), $this->json('app:reading:list', ['--publication' => $weekly]));
        self::assertEquals(
            ['canDownload' => true] + $this->read('/api/reading/issues/' . $this->id($this->issue), $this->administrator),
            $this->json('app:reading:list', ['--issue' => $this->id($this->issue)]),
        );
        $table = $this->console('app:reading:list', ['--publication' => $weekly, '--limit' => '1']);
        self::assertStringContainsString('week 52 of 2026', $table->getDisplay());
        self::assertSame(Command::INVALID, $this->console('app:reading:list', ['--limit' => '101'])->getStatusCode());
        self::assertSame(Command::FAILURE, $this->console('app:reading:list', ['--publication' => str_repeat('a', 21)])->getStatusCode());
    }

    private function position(User $member, Issue $issue, ?int $page, string $observedAt, ?string $readAt): void
    {
        $this->connection()->insert('reading_positions', [
            'user_id' => $member->getId()->toString(),
            'issue_id' => $issue->getId()->toString(),
            'page' => $page,
            'observed_at' => $observedAt,
            'read_at' => $readAt,
        ]);
    }

    /**
     * @param list<list<mixed>> $rows    the member's ID first
     * @param list<User>        $members
     *
     * @return list<list<mixed>> in the order of the members
     */
    private static function sorted(array $rows, array $members): array
    {
        $byMember = array_column($rows, null, 0);

        return array_map(static fn (User $member): array => $byMember[$member->getId()->toString()], $members);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<array{string, string, string}> path, reason and state of this library's files
     */
    private function reviews(array $data): array
    {
        $own = array_filter($data, fn (array $review): bool => $review['issue']['libraryPublicId'] === $this->library->getPublicId()->toString());

        return array_map(static fn (array $review): array => [$review['copy']['path'], $review['reason'], $review['issue']['state']], array_values($own));
    }

    private function id(Issue $issue): string
    {
        return $issue->getPublicId()->toString();
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<array-key, mixed>
     */
    private function json(string $command, array $input): array
    {
        $tester = $this->console($command, $input + ['--json' => true]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());

        return json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** How many rounds that find languages wait in the queue since the last request or command. */
    private function languageRounds(): int
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return count(array_filter($transport->getSent(), static fn (Envelope $sent): bool => $sent->getMessage() instanceof FindLanguagesMessage));
    }

    /** @param array<string, mixed> $input */
    private function console(string $command, array $input): CommandTester
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find($command));
        $tester->execute($input, ['interactive' => false, 'capture_stderr_separately' => true]);

        return $tester;
    }
}
