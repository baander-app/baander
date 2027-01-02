<?php

declare(strict_types=1);

namespace App\Tests\Functional\Books;

use App\Auth\Domain\Model\User;
use App\Books\Domain\Model\Book;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\Place;
use App\Library\Domain\Model\Library;
use App\Tests\Functional\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class BookPositionTest extends TestCase
{
    use BuildsBookLibrary;

    private const string FIRST = 'Den første aften kom færgen sent, og ingen stod på kajen for at tage imod den.';
    private const string SECOND = 'Fyret blinkede to gange, og så var der stille på øen, til vinden kom fra vest.';

    private User $member;
    private Library $library;
    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->library = $this->library(null, $this->member);
        $this->book = $this->book($this->library, new BookFacts('Fyrmesteren'), [self::FIRST, self::SECOND, 'Noter til bogen']);
    }

    public function testAPlaceIsKeptForItsMemberAlone(): void
    {
        $state = $this->report(2, 7, [2, 40]);

        self::assertSame(['section' => 2, 'character' => 7], $state['place']);
        self::assertSame(floor(10_000 * (mb_strlen(self::FIRST) + 40) / (mb_strlen(self::FIRST . self::SECOND) + 15)) / 10_000, $state['progress'], 'What was in sight counts as read.');
        self::assertNull($state['readAt']);
        self::assertSame($state, $this->reading());
        self::assertSame($state['progress'], $this->read('/api/books', $this->member)[0]['reading']['progress']);
        self::assertNull($this->read($this->path(), $this->createAdminUser())['reading']['place']);
    }

    public function testAPlaceWithoutTheEndOfItsSightCountsToItsFirstWord(): void
    {
        $this->report(2, 7, [2, 40]);
        $this->connection()->executeStatement('UPDATE book_positions SET characters_in_sight = NULL');

        $expected = floor(10_000 * (mb_strlen(self::FIRST) + 7) / (mb_strlen(self::FIRST . self::SECOND) + 15)) / 10_000;
        self::assertSame($expected, $this->reading()['progress']);
        self::assertSame($expected, $this->read('/api/user/continue-reading/books', $this->member)[0]['reading']['progress']);
    }

    public function testTheNewestReportWinsAndTheFutureCountsAsNow(): void
    {
        $this->report(2, 7, [2, 40], '2026-12-30T10:00:00Z');

        self::assertSame(['section' => 2, 'character' => 7], $this->report(1, 3, [1, 40], '2026-12-30T09:59:59Z')['place']);
        self::assertSame(['section' => 1, 'character' => 3], $this->report(1, 3, [1, 40], '2100-01-01T00:00:00Z')['place']);
        self::assertSame(['section' => 1, 'character' => 9], $this->report(1, 9, [1, 40])['place'], 'A clock that runs ahead does not outdo later reports.');
    }

    public function testTheLastPageMarksTheBookAsReadAndAMemberCanBeginAgain(): void
    {
        $this->report(2, 7, [2, 40]);

        $state = $this->report(2, 60, [3, 15]);
        self::assertNotNull($state['readAt']);
        self::assertSame([null, null], [$state['place'], $state['progress']]);
        self::assertSame([], $this->read('/api/user/continue-reading/books', $this->member));

        $again = $this->report(1, 5, [1, 40]);
        self::assertSame([['section' => 1, 'character' => 5], $state['readAt']], [$again['place'], $again['readAt']]);
        self::assertSame(['Fyrmesteren'], array_column($this->read('/api/user/continue-reading/books', $this->member), 'title'));
    }

    public function testABookIsReadOnceAllOfItsTextHasBeenInSight(): void
    {
        $this->book = $this->book($this->library, new BookFacts('Havnefogeden'), [self::FIRST, self::SECOND, 'Noter'], backMatter: new Place(2, 53));

        self::assertNull($this->report(2, 0, [2, 52])['readAt']);
        self::assertNotNull($this->report(2, 30, [2, 53])['readAt']);
    }

    public function testAMarkSetsAndForgetsWhatWasRead(): void
    {
        $this->report(2, 7, [2, 40], '2026-12-30T10:00:00Z');

        self::assertNotNull($this->mark(true)['readAt']);
        $unread = $this->mark(false);
        self::assertSame([null, null, null], [$unread['place'], $unread['progress'], $unread['readAt']]);
        self::assertNull($this->report(2, 9, [2, 40], '2026-12-30T11:00:00Z')['place'], 'A report from before the mark comes late.');
    }

    public function testWhatIsBegunIsListedTheLastReadFirst(): void
    {
        $other = $this->book($this->library, new BookFacts('Havnefogeden'), [self::FIRST, self::SECOND]);
        $this->book($this->library, new BookFacts('Ikke begyndt'));
        $this->report(1, 7, [1, 40], '2026-12-30T10:00:00Z');
        $this->book = $other;
        $this->report(1, 7, [1, 40], '2026-12-30T11:00:00Z');

        self::assertSame(['Havnefogeden', 'Fyrmesteren'], array_column($this->read('/api/user/continue-reading/books', $this->member), 'title'));
        $this->removeFilesOf($other);
        self::assertSame(['Fyrmesteren'], array_column($this->read('/api/user/continue-reading/books', $this->member), 'title'));
    }

    public function testAPlaceThatTheBookDoesNotHaveIsRefused(): void
    {
        foreach ([[4, 0, [4, 0]], [1, 500, [1, 500]], [1, 3, [2, 500]], [2, 7, [2, 6]], [2, 7, [1, 70]]] as [$section, $character, $end]) {
            self::assertSame(422, $this->put($section, $character, $end)->getStatusCode(), "$section:$character");
        }
        foreach ([['section' => 0], ['character' => -1], ['end' => null], ['end' => ['section' => 1]], ['observedAt' => 'yesterday']] as $wrong) {
            $body = [...['section' => 1, 'character' => 3, 'end' => ['section' => 1, 'character' => 9], 'observedAt' => '2026-12-30T10:00:00Z'], ...$wrong];
            self::assertSame(422, $this->authenticatedRequest('PUT', $this->path() . '/position', $this->member, $body)->getStatusCode(), (string) json_encode($wrong));
        }
        self::assertNull($this->reading()['place']);
    }

    public function testAPlaceOfAFormerTextIsRefusedWhenTheClientSaysWhichItCountedIn(): void
    {
        $body = ['section' => 1, 'character' => 3, 'end' => ['section' => 1, 'character' => 9], 'observedAt' => '2026-12-30T10:00:00Z', 'revision' => $this->read($this->path(), $this->member)['revision']];
        $this->send('PUT', $this->path() . '/position', $this->member, $body);

        $this->replaceText(['Et nyt forord til den nye udgave.', self::FIRST]);
        $refused = $this->assertJsonResponse($this->authenticatedRequest('PUT', $this->path() . '/position', $this->member, [...$body, 'character' => 5, 'observedAt' => '2026-12-30T11:00:00Z']), 409);

        self::assertSame('book_changed', $refused['error']['details']['reason']);
        self::assertSame(['section' => 2, 'character' => 3], $this->reading()['place']);
    }

    public function testAPlaceStandsAtItsWordsWhenTheTextOfTheBookChanged(): void
    {
        $this->report(2, mb_strpos(self::SECOND, 'stille'), [2, 70]);

        $this->replaceText(['Et nyt forord til den nye udgave.', self::FIRST . ' ' . self::SECOND]);

        $state = $this->reading();
        self::assertSame(['section' => 2, 'character' => mb_strlen(self::FIRST) + 1 + mb_strpos(self::SECOND, 'stille')], $state['place']);
        $foreword = mb_strlen('Et nyt forord til den nye udgave.');
        self::assertSame(floor(10_000 * ($foreword + mb_strlen(self::FIRST) + 71) / ($foreword + mb_strlen(self::FIRST . ' ' . self::SECOND))) / 10_000, $state['progress'], 'As much is in sight as before.');
        $this->replaceText([self::FIRST, self::SECOND, 'Noter til bogen']);
        self::assertSame(['section' => 2, 'character' => mb_strpos(self::SECOND, 'stille')], $this->reading()['place']);
    }

    public function testAnotherFileOfTheBookAnswersInItsOwnCount(): void
    {
        $this->report(2, mb_strpos(self::SECOND, 'stille'), [2, 70]);
        $this->bookFile($this->book, 'second.epub', [self::FIRST . ' ' . self::SECOND]);
        $this->connection()->executeStatement("UPDATE library_file_index SET available = FALSE WHERE path LIKE '%/Fyrmesteren.epub'");

        self::assertSame(['section' => 1, 'character' => mb_strlen(self::FIRST) + 1 + mb_strpos(self::SECOND, 'stille')], $this->reading()['place']);
    }

    public function testABookThatCannotBeOpenedTakesNoPlaceAndKeepsTheOneItHas(): void
    {
        $this->report(2, 7, [2, 40]);
        $this->removeFilesOf($this->book);
        $this->bookFile($this->book, 'damaged.epub', [], condition: BookCondition::Damaged);

        self::assertNull($this->reading()['place']);
        self::assertSame(409, $this->put(1, 0, [1, 4])->getStatusCode());
        self::assertSame([7], $this->connection()->fetchFirstColumn('SELECT char_index FROM book_positions'));
        self::assertNotNull($this->mark(true)['readAt']);
    }

    /** @param list<string> $sections */
    private function replaceText(array $sections): void
    {
        $this->connection()->executeStatement('DELETE FROM library_file_index');
        foreach ($this->bookRepository()->findFilesOfBook($this->book->getId()) as $file) {
            $this->bookRepository()->removeFile($file);
        }
        $this->bookFile($this->book, 'Fyrmesteren.epub', $sections);
    }

    /**
     * @param array{int, int} $end
     *
     * @return array<string, mixed>
     */
    private function report(int $section, int $character, array $end, ?string $observedAt = null): array
    {
        return $this->assertJsonResponse($this->put($section, $character, $end, $observedAt), 200, 'data')['data'];
    }

    /** @param array{int, int} $end */
    private function put(int $section, int $character, array $end, ?string $observedAt = null): Response
    {
        return $this->authenticatedRequest('PUT', $this->path() . '/position', $this->member, [
            'section' => $section,
            'character' => $character,
            'end' => ['section' => $end[0], 'character' => $end[1]],
            'observedAt' => $observedAt ?? new \DateTimeImmutable()->format('Y-m-d\TH:i:s.uP'),
        ]);
    }

    /** @return array<string, mixed> */
    private function mark(bool $read): array
    {
        return $this->send('PUT', $this->path() . '/read', $this->member, ['read' => $read]);
    }

    /** @return array<string, mixed> */
    private function reading(): array
    {
        return $this->read($this->path(), $this->member)['reading'];
    }

    private function path(): string
    {
        return '/api/books/' . $this->book->getPublicId();
    }
}
