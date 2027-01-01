<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Auth\Domain\Model\User;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Model\Publication;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReadingSearchTest extends TestCase
{
    use BuildsReadingLibrary;

    /** @param list<string> $titles */
    #[DataProvider('titleQueries')]
    public function testATitleIsFoundByAnyOfItsWordsInEitherSpelling(string $query, array $titles): void
    {
        $member = $this->createTestUser();
        $library = $this->library($member);
        foreach (['Ærø Tidende', 'Café Journal', "Baker's Weekly", 'Sample Weekly'] as $title) {
            $this->issue($this->publication($library, $title), $title . '.pdf');
        }

        self::assertSame($titles, array_column($this->read('/api/reading/publications?q=' . rawurlencode($query), $member), 'title'));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function titleQueries(): iterable
    {
        yield 'words in another order' => ['weekly SAMPLE', ['Sample Weekly']];
        yield 'a transcription' => ['aeroe', ['Ærø Tidende']];
        yield 'native letters' => ['tidende ærø', ['Ærø Tidende']];
        yield 'without the accent' => ['cafe', ['Café Journal']];
        yield 'without the apostrophe' => ['bakers week', ["Baker's Weekly"]];
        yield 'a wildcard is a character' => ['%', []];
    }

    /** @param list<string> $files */
    #[DataProvider('issueQueries')]
    public function testAnIssueIsFoundByItsTitleWithItsDateWeekOrNumber(string $query, array $files): void
    {
        $member = $this->createTestUser();
        $library = $this->library($member);
        $issues = [];
        foreach ([
            'Harbour Weekly' => ['Harbour.Weekly.Week.52.2026.pdf', 'Harbour.Weekly.Week.51.2026.pdf'],
            'Harbour Daily' => ['Harbour.Daily.17.12.2026.pdf', 'Harbour.Daily.17.11.2026.pdf'],
            'Garden Monthly' => ['Garden.Monthly.March.2027.pdf', 'Garden.Monthly.Nr.12.2025.pdf'],
            'Formula 1 News' => ['Formula 1 News Nr. 1281.pdf'],
        ] as $title => $names) {
            $publication = $this->publication($library, $title);
            foreach ($names as $name) {
                $issues[$this->issue($publication, $name)->getPublicId()->toString()] = $name;
            }
        }

        $found = array_column($this->read('/api/reading/issues?q=' . rawurlencode($query), $member), 'publicId');

        self::assertSame($files, array_map(static fn (string $issue): string => $issues[$issue], $found));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function issueQueries(): iterable
    {
        yield 'week' => ['harbour weekly week 52', ['Harbour.Weekly.Week.52.2026.pdf']];
        yield 'week in Danish' => ['harbour uge 51', ['Harbour.Weekly.Week.51.2026.pdf']];
        yield 'a number that may be anything' => ['harbour 17', ['Harbour.Daily.17.12.2026.pdf', 'Harbour.Daily.17.11.2026.pdf']];
        yield 'date as English lists show it' => ['harbour daily December 17, 2026', ['Harbour.Daily.17.12.2026.pdf']];
        yield 'date as Danish lists show it' => ['harbour daily 17. december 2026', ['Harbour.Daily.17.12.2026.pdf']];
        yield 'date in digits' => ['17.12.2026', ['Harbour.Daily.17.12.2026.pdf']];
        yield 'ISO date' => ['daily 2026-11-17', ['Harbour.Daily.17.11.2026.pdf']];
        yield 'a date that does not exist' => ['daily 31.2.2026', []];
        yield 'month' => ['garden März', ['Garden.Monthly.March.2027.pdf']];
        yield 'the beginning of a month' => ['harbour nove', ['Harbour.Daily.17.11.2026.pdf']];
        yield 'year' => ['harbour weekly 2026', ['Harbour.Weekly.Week.52.2026.pdf', 'Harbour.Weekly.Week.51.2026.pdf']];
        yield 'number' => ['no. 12 garden', ['Garden.Monthly.Nr.12.2025.pdf']];
        yield 'number after a title with a number' => ['formula 1 #1281', ['Formula 1 News Nr. 1281.pdf']];
        yield 'a title alone' => ['harbour', []];
        yield 'a title that is no other' => ['garden week 52', []];
        yield 'nothing' => ['', []];
    }

    /** @param list<string> $files */
    #[DataProvider('storyQueries')]
    public function testAComicIsFoundByItsStoryAndNotByItsTitleAlone(string $query, array $files): void
    {
        $member = $this->createTestUser();
        $library = $this->library($member);
        $issues = [];
        foreach ([
            'Sofus' => ['Sofus 06 - Tors brudefærd (1980).cbz', 'Sofus 05 - Den blå lygte (1979).cbz', 'Sofus 04 - Sofus på Café 51 (1978).cbz'],
            'The Harbour' => ['The Harbour 012 - The Return (2019).cbz', 'The Harbour 011 (2019).cbz'],
        ] as $title => $names) {
            $publication = $this->publication($library, $title);
            foreach ($names as $name) {
                $issues[$this->issue($publication, $name)->getPublicId()->toString()] = $name;
            }
        }

        $found = array_column($this->read('/api/reading/issues?q=' . rawurlencode($query), $member), 'publicId');

        self::assertSame($files, array_map(static fn (string $issue): string => $issues[$issue], $found));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function storyQueries(): iterable
    {
        yield 'the story' => ['den blå lygte', ['Sofus 05 - Den blå lygte (1979).cbz']];
        yield 'a word of it in another spelling' => ['BLAA', ['Sofus 05 - Den blå lygte (1979).cbz']];
        yield 'title and story' => ['sofus brudefaerd', ['Sofus 06 - Tors brudefærd (1980).cbz']];
        yield 'title, number and story' => ['sofus 5 lygte', ['Sofus 05 - Den blå lygte (1979).cbz']];
        yield 'title and another number' => ['sofus 6 lygte', []];
        yield 'a number in the story' => ['cafe 51', ['Sofus 04 - Sofus på Café 51 (1978).cbz']];
        yield 'the title alone, which is in a story too' => ['sofus', []];
        yield 'words of the title alone, of which a story has one' => ['the harbour', []];
        yield 'a word that only the story has beside one that both have' => ['the return', ['The Harbour 012 - The Return (2019).cbz']];
        yield 'number' => ['harbour 11', ['The Harbour 011 (2019).cbz']];
        yield 'a word that is nowhere' => ['sofus wolf', []];
    }

    public function testIssuesAreFoundOnlyWhereTheMemberCanOpenThem(): void
    {
        $member = $this->createTestUser();
        $this->issue($this->publication($this->library(), 'Harbour Weekly'), 'Harbour.Weekly.Week.52.2026.pdf');
        $gone = $this->issue($this->publication($this->library($member), 'Harbour Weekly'), 'Harbour.Weekly.Week.52.2026.pdf');
        $this->removeFilesOf($gone);

        $page = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/reading/issues?q=week+52', $member), 200, 'data');

        self::assertSame([[], 0], [$page['data'], $page['meta']['total']]);
    }

    public function testPagesThatHoldEveryWordAreAnsweredUnderTheirIssues(): void
    {
        $member = $this->createTestUser();
        $library = $this->library($member);
        $weekly = $this->publication($library, 'Harbour Weekly');
        $older = $this->issueWithText($weekly, 'Harbour.Weekly.Week.51.2026.pdf', ['', 'The ferry sails. No ferry waits, and the ferry has a kiosk.', 'A kiosk opens.']);
        $newer = $this->issueWithText($weekly, 'Harbour.Weekly.Week.52.2026.pdf', ['Ferries and kiosks', 'nothing', 'The kiosk by the ferry']);

        $response = $this->authenticatedRequest('GET', '/api/reading/search?q=Ferry+KIOSK', $member);
        $found = $this->assertJsonResponse($response, 200, 'data')['data'];

        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(2, $found['total']);
        self::assertSame(
            [[$older->getPublicId()->toString(), [2]], [$newer->getPublicId()->toString(), [3]]],
            self::places($found),
        );
        self::assertEquals($this->summaryOf($older, $member), $found['issues'][0]['issue']);
        self::assertSame(
            [
                ['text' => 'The ', 'match' => false],
                ['text' => 'kiosk', 'match' => true],
                ['text' => ' by the ', 'match' => false],
                ['text' => 'ferry', 'match' => true],
            ],
            $found['issues'][1]['pages'][0]['line'],
        );
    }

    #[DataProvider('wordQueries')]
    public function testAWordFindsItsOtherSpellingsAndLongerWords(string $query, bool $found): void
    {
        $member = $this->createTestUser();
        $this->issueWithText(
            $this->publication($this->library($member), 'Harbour Weekly'),
            'Harbour.Weekly.Week.52.2026.pdf',
            ['Kaffemaskinen på Ærø koster 1500 kroner. Übergröße: Straße in Malmö. EU-idéer, คุณอยู่ที่ไหน, o' . "\u{FB03}" . "ce, or COVID-19 and covid19.\nGrøn\nenergi, sol og vind."],
        );

        self::assertSame($found ? 1 : 0, $this->read('/api/reading/search?q=' . rawurlencode($query), $member)['total']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function wordQueries(): iterable
    {
        yield 'a compound and a definite form' => ['kaffe', true];
        yield 'not within a word' => ['maskinen', false];
        yield 'a transcription' => ['aeroe', true];
        yield 'Swedish letters' => ['malmoe', true];
        yield 'German letters' => ['uebergroesse', true];
        yield 'without the accent' => ['ideer', true];
        yield 'with another accent' => ['idèer', true];
        yield 'a letter that is no other with an accent' => ['malmo', false];
        yield 'a Thai word inside of a sentence' => ['ที่ไหน', true];
        yield 'sharp s' => ['strasse', true];
        yield 'a short word' => ['eu', true];
        yield 'the beginning of a word in two letters' => ['ka', false];
        yield 'a whole number' => ['1500', true];
        yield 'the beginning of a number' => ['150', false];
        yield 'a word in a ligature' => ['office', true];
        yield 'words apart in another order' => ['kroner kaffe', true];
        yield 'a word that is an operator in upper case' => ['OR', true];
        yield 'an operator between words' => ['kaffe OR absent', false];
        yield 'letters and digits' => ['covid19', true];
        yield 'signs of the query language' => ['(kaffe) -"kroner" *~<>\\', true];
        yield 'signs alone' => ['"*(', false];
        yield 'a phrase' => ['"koster 1500 kroner"', true];
        yield 'a phrase over the end of a line' => ['"grøn energi"', true];
        yield 'a phrase in another spelling' => ['“paa aeroe”', true];
        yield 'a phrase in another order' => ['"1500 koster"', false];
        yield 'a phrase with words between' => ['"koster kroner"', false];
        yield 'a phrase without the comma of the page' => ['"energi sol"', false];
        yield 'a phrase with the comma of the page' => ['"energi, sol"', true];
        yield 'a phrase with a hyphen' => ['"covid-19"', true];
        yield 'a word in quotation marks is whole' => ['"kaffe"', false];
        yield 'a whole word in quotation marks' => ['"kaffemaskinen"', true];
        yield 'a phrase and a word' => ['"grøn energi" kaffe', true];
        yield 'a phrase and an absent word' => ['"grøn energi" absent', false];
        yield 'a phrase that is still typed' => ['"grøn ener', true];
        yield 'signs of the query language in a phrase' => ['"sol\\" og* vind"', false];
    }

    public function testAPhraseIsOnePieceOfTheLine(): void
    {
        $member = $this->createTestUser();
        $issue = $this->issueWithText($this->publication($this->library($member), 'Harbour Weekly'), 'Harbour.Weekly.Week.52.2026.pdf', ["Energi er grøn.\nGrøn\nenergi, sagde Ghita."]);

        $found = $this->read('/api/reading/issues/' . $issue->getPublicId()->toString() . '/search?q=' . rawurlencode('"grøn energi"'), $member);

        $matches = array_filter($found['pages'][0]['line'], static fn (array $piece): bool => $piece['match']);
        self::assertSame(['Grøn energi'], array_column($matches, 'text'));
    }

    public function testAnIssueWithTwoCopiesAnswersFromTheOneTheReaderShows(): void
    {
        $member = $this->createTestUser();
        $issue = $this->issue($this->publication($this->library($member), 'Harbour Weekly'), 'Harbour.Weekly.Week.52.2026.pdf');
        $this->text($this->copy($issue, 'small.pdf', hasText: true, size: 2000), ['ferry', 'none']);
        $this->text($this->copy($issue, 'best.pdf', hasText: true, size: 5000), ['none', 'ferry']);
        $this->text($this->copy($issue, 'larger-but-gone.pdf', hasText: true, size: 9000, available: false), ['ferry', 'ferry', 'ferry']);
        $path = '/api/reading/issues/' . $issue->getPublicId()->toString();

        self::assertSame([[$issue->getPublicId()->toString(), [2]]], $this->read('/api/reading/search?q=ferry', $member) |> self::places(...));
        self::assertSame([2], array_column($this->read($path . '/search?q=ferry', $member)['pages'], 'page'));
        self::assertSame('ferry', $this->read($path . '/pages/2/text', $member)['text']);
    }

    public function testWordsAreFoundOnlyWhereTheMemberCanOpenTheIssue(): void
    {
        $member = $this->createTestUser();
        $hidden = $this->issueWithText($this->publication($this->library(), 'Harbour Weekly'), 'Harbour.Weekly.Week.52.2026.pdf', ['ferry']);
        $gone = $this->issueWithText($this->publication($this->library($member), 'Harbour Weekly'), 'Harbour.Weekly.Week.52.2026.pdf', ['ferry']);
        $this->removeFilesOf($gone);

        self::assertSame(['total' => 0, 'issues' => []], $this->read('/api/reading/search?q=ferry', $member));
        foreach ([$hidden, $gone] as $issue) {
            $path = "/api/reading/issues/{$issue->getPublicId()->toString()}/search?q=ferry";
            self::assertSame(404, $this->authenticatedRequest('GET', $path, $member)->getStatusCode());
        }
    }

    public function testASearchAnswersTheFiftyBestPagesInTheOrderOfTheIssueAndCountsAll(): void
    {
        $member = $this->createTestUser();
        $publication = $this->publication($this->library($member), 'Harbour Weekly');
        $texts = [...array_fill(0, 60, 'One ferry.'), 'A ferry, a second ferry and a third ferry.', 'Two: ferry, ferry.'];
        $issue = $this->issueWithText($publication, 'Harbour.Weekly.Week.52.2026.pdf', $texts);
        $this->issueWithText($publication, 'Harbour.Weekly.Week.51.2026.pdf', ['ferry']);

        $found = $this->read("/api/reading/issues/{$issue->getPublicId()->toString()}/search?q=ferry", $member);

        self::assertSame(62, $found['total']);
        self::assertSame([...range(1, 48), 61, 62], array_column($found['pages'], 'page'));
        self::assertSame(63, $this->read('/api/reading/search?q=ferry', $member)['total']);
    }

    public function testAnIssueWithoutTextAndAnEmptyQueryAnswerNoPages(): void
    {
        $member = $this->createTestUser();
        $issue = $this->issue($this->publication($this->library($member), 'Harbour Weekly'), 'Harbour.Weekly.Week.52.2026.pdf');

        self::assertSame(['total' => 0, 'pages' => []], $this->read("/api/reading/issues/{$issue->getPublicId()->toString()}/search?q=ferry", $member));
        self::assertSame(['total' => 0, 'issues' => []], $this->read('/api/reading/search', $member));
    }

    public function testAQueryThatIsTooLongIsRefused(): void
    {
        $member = $this->createTestUser();
        $longest = str_repeat('ø', 200);

        foreach (['/api/reading/search?q=', '/api/reading/issues?q='] as $path) {
            self::assertSame(200, $this->authenticatedRequest('GET', $path . rawurlencode($longest), $member)->getStatusCode());
            self::assertSame(400, $this->authenticatedRequest('GET', $path . rawurlencode($longest . 'ø'), $member)->getStatusCode());
        }
    }

    /** @param list<string> $texts of the pages */
    private function issueWithText(Publication $publication, string $file, array $texts): Issue
    {
        $issue = $this->issue($publication, $file, count($texts));
        $copy = $this->copy($issue, 'text-' . $file, count($texts), hasText: true);
        $this->text($copy, $texts);

        return $issue;
    }

    /** @param list<string> $texts of the pages */
    private function text(IssueCopy $copy, array $texts): void
    {
        $this->publications()->replaceText($copy, $texts);
    }

    /** @return array<string, mixed> the issue as the lists show it */
    private function summaryOf(Issue $issue, User $member): array
    {
        $detail = $this->read('/api/reading/issues/' . $issue->getPublicId()->toString(), $member);

        return array_diff_key($detail, ['pageSizes' => 0, 'hasText' => 0, 'fileType' => 0, 'canDownload' => 0, 'previous' => 0, 'next' => 0]);
    }

    /**
     * @param array<array-key, mixed> $found
     *
     * @return list<array{string, list<int>}> each issue with its pages
     */
    private static function places(array $found): array
    {
        return array_map(
            static fn (array $match): array => [$match['issue']['publicId'], array_column($match['pages'], 'page')],
            $found['issues'],
        );
    }
}
