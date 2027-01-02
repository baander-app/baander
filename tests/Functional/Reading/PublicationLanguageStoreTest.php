<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Library\Domain\Model\Library;
use App\Reading\Application\Port\PageRecognitionStoreInterface;
use App\Reading\Application\Port\PublicationLanguageStoreInterface;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\Publication;
use App\Tests\Functional\TestCase;

/** Which titles wait for a language, what is read of them, and what a stored language outlives. */
final class PublicationLanguageStoreTest extends TestCase
{
    use BuildsReadingLibrary;

    private Library $library;
    private Publication $weekly;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = $this->library();
        $this->weekly = $this->publication($this->library, 'Sample Weekly');
    }

    public function testATitleWaitsOnceItHasWordsAndUntilTheyWereCounted(): void
    {
        $issue = $this->issue($this->weekly, 'Sample.Weekly.Week.51.2026.pdf');
        self::assertNull($this->languages()->next(), 'Nothing of it has words.');

        $this->write($issue, ['forside', '', 'bagside']);
        self::assertTrue($this->keepNext(null));
        self::assertNull($this->languages()->next(), 'The same words say the same again.');

        $this->write($this->issue($this->weekly, 'Sample.Weekly.Week.52.2026.pdf'), ['mere']);
        self::assertTrue($this->keepNext('da'), 'A file has come.');

        $this->write($this->issue($this->weekly, 'Sample.Weekly.Week.53.2026.pdf'), ['endnu mere']);
        self::assertNull($this->languages()->next(), 'It has a language.');
    }

    public function testEachRecognizedPageLetsTheTitleWaitAgain(): void
    {
        $this->issue($this->weekly, 'Sample.Weekly.Week.52.2026.pdf', pages: 3);
        foreach ([1, 2, 3] as $page) {
            $this->recognize('ord');
            self::assertTrue($this->keepNext(null), 'Page ' . $page);
            self::assertNull($this->languages()->next());
        }
    }

    public function testAnIssueBringsItsWordsAlongToAnotherTitle(): void
    {
        // The file that moves is older than all that the other title has, so the file alone would say nothing new.
        $moved = $this->issue($this->publication($this->library, 'Sample Monthly'), 'Sample.Monthly.Week.50.2026.pdf');
        $this->write($moved, ['et']);
        $this->write($this->issue($this->weekly, 'Sample.Weekly.Week.51.2026.pdf'), ['to']);
        // Both titles are looked at, and none waits any more.
        $this->keepNext(null);
        $this->keepNext(null);

        $moved->placeUnder($this->weekly);
        $this->publications()->saveIssue($moved);

        $waiting = $this->languages()->next() ?? self::fail('The words have come to the other title.');
        self::assertEquals($this->weekly->getId(), $waiting->id);
    }

    public function testAComicNeverWaits(): void
    {
        $comic = $this->issue($this->publication($this->library, 'Sample Tales'), 'Sample Tales 012 (2019).cbz');
        // An import stores none for a comic.
        $this->write($comic, ['ord']);

        self::assertNull($this->languages()->next());
    }

    public function testWhatSomebodySetStaysUntilItIsGivenBack(): void
    {
        $this->write($this->issue($this->weekly, 'Sample.Weekly.Week.52.2026.pdf'), ['ord']);
        $title = $this->languages()->next() ?? self::fail('The title waits.');
        $this->languages()->set($this->weekly->getId(), 'no');

        self::assertFalse($this->languages()->keep($title, 'da'), 'The round had begun before.');
        self::assertSame(['no', true], $this->stored());
        self::assertNull($this->languages()->next());

        $this->languages()->set($this->weekly->getId(), null);
        self::assertSame([null, false], $this->stored());
        self::assertTrue($this->keepNext('da'));
        self::assertSame(['da', false], $this->stored());

        $this->languages()->set($this->weekly->getId(), null);
        self::assertTrue($this->keepNext('da'), 'A language that the server found is given back as well.');
    }

    public function testAnImportThatHadReadTheTitleBeforeLeavesTheLanguage(): void
    {
        $this->write($this->issue($this->weekly, 'Sample.Weekly.Week.52.2026.pdf'), ['ord']);
        $read = $this->publications()->find($this->weekly->getId()) ?? self::fail('The title is there.');
        $this->keepNext('da');
        $read->respell('Sample Weekly!');
        $this->publications()->save($read);
        self::assertSame(['da', false], $this->stored());

        $this->languages()->set($this->weekly->getId(), 'no');
        $read->turnRightToLeft();
        $this->publications()->save($read);
        self::assertSame(['no', true], $this->stored());
    }

    public function testTheNewestIssuesAreReadFirstAndNoMorePagesThanAsked(): void
    {
        $this->write($this->issue($this->weekly, 'Sample.Weekly.Week.50.2026.pdf'), ['50a', '50b']);
        $this->write($this->issue($this->weekly, 'Sample.Weekly.Week.52.2026.pdf'), ['52a', '', '52c']);
        $this->issue($this->weekly, 'Sample.Weekly.Week.53.2026.pdf');
        $this->write($this->issue($this->weekly, 'Sample.Weekly.Week.51.2026.pdf'), ['51a']);
        $this->write($this->issue($this->publication($this->library, 'Sample Monthly'), 'Sample.Monthly.Week.53.2026.pdf'), ['another title']);

        self::assertSame(['52a', '52c', '51a', '50a', '50b'], $this->languages()->pages($this->weekly->getId(), 60));
        self::assertSame(['52a', '52c', '51a', '50a'], $this->languages()->pages($this->weekly->getId(), 4));
    }

    public function testAnOpenPageHearsOfALanguageButNotOfALookWithoutOne(): void
    {
        $this->write($this->issue($this->weekly, 'Sample.Weekly.Week.52.2026.pdf'), ['ord']);
        $title = $this->languages()->next() ?? self::fail('The title waits.');
        $announced = fn (): array => $this->connection()->fetchAllNumeric('DELETE FROM query_change_inbox RETURNING family, scope_kind, scope_id');
        $expected = [['catalog', 'library', $this->weekly->getLibraryId()->toString()]];
        $announced();

        $this->languages()->keep($title, null);
        self::assertSame([], $announced());
        $this->languages()->keep($title, 'da');
        self::assertSame($expected, $announced());
        $this->languages()->set($this->weekly->getId(), 'da');
        self::assertSame($expected, $announced(), 'The same language is somebody\'s now.');
        $this->languages()->set($this->weekly->getId(), null);
        self::assertSame($expected, $announced());
    }

    /** @param list<string> $pages */
    private function write(Issue $issue, array $pages): void
    {
        $this->publications()->replaceText($this->publications()->findCopiesOfIssue($issue->getId())[0], $pages);
    }

    private function recognize(string $text): void
    {
        $store = self::getContainer()->get(PageRecognitionStoreInterface::class);
        $store->keep($store->next() ?? self::fail('A page waits.'), $text, [['text' => $text, 'box' => [1, 2, 3, 4], 'line' => 0, 'block' => 0]]);
    }

    private function keepNext(?string $language): bool
    {
        return $this->languages()->keep($this->languages()->next() ?? self::fail('A title waits.'), $language);
    }

    /** @return array{?string, bool} the language, and whether somebody set it */
    private function stored(): array
    {
        /** @var array{?string, bool} */
        return $this->connection()->fetchNumeric('SELECT language, language_locked FROM publications WHERE id = ?', [$this->weekly->getId()->toString()]);
    }

    private function languages(): PublicationLanguageStoreInterface
    {
        return self::getContainer()->get(PublicationLanguageStoreInterface::class);
    }
}
