<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Application\Service;

use App\Reading\Application\Service\ComicInfoReader;
use App\Reading\Domain\ValueObject\IssueDate;
use App\Reading\Domain\ValueObject\StatedIssue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComicInfoReaderTest extends TestCase
{
    public function testItReadsWhatNamesTheIssue(): void
    {
        $xml = <<<'XML'
            <?xml version="1.0" encoding="utf-8"?>
            <ComicInfo xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
              <Title>Den gyldne kahyt</Title>
              <Series>Sample &amp; Tale</Series>
              <Number>012</Number>
              <Volume>2016</Volume>
              <Summary>A text <b>with</b> <Series>another series</Series></Summary>
              <Year>2019</Year>
              <Month>3</Month>
              <Day>17</Day>
              <Writer>Ghita Nørby</Writer>
              <Manga>YesAndRightToLeft</Manga>
              <Pages><Page Image="0" Type="FrontCover" /></Pages>
            </ComicInfo>
            XML;

        self::assertEquals(
            new StatedIssue('Sample & Tale', '12', 2016, 'Den gyldne kahyt', IssueDate::day(2019, 3, 17), rightToLeft: true, isChapter: true),
            new ComicInfoReader()->read($xml),
        );
    }

    #[DataProvider('fields')]
    public function testItReadsEachFieldByItself(string $fields, ?StatedIssue $stated): void
    {
        self::assertEquals($stated, new ComicInfoReader()->read("<ComicInfo>{$fields}</ComicInfo>"));
    }

    /** @return iterable<string, array{string, ?StatedIssue}> */
    public static function fields(): iterable
    {
        yield 'none' => ['', null];
        yield 'values for nothing' => ['<Series/><Number> </Number><Title>-1</Title><Volume>-1</Volume><Year>-1</Year><Month>-1</Month><Day>-1</Day><Manga>Unknown</Manga>', null];
        yield 'a month' => ['<Year>2019</Year><Month>03</Month><Day>-1</Day>', new StatedIssue(date: IssueDate::month(2019, 3))];
        yield 'a year' => ['<Year>2019</Year>', new StatedIssue(year: 2019)];
        yield 'a month that does not exist' => ['<Year>2019</Year><Month>13</Month>', new StatedIssue(year: 2019)];
        yield 'a day that does not exist' => ['<Year>2019</Year><Month>2</Month><Day>31</Day>', new StatedIssue(date: IssueDate::month(2019, 2))];
        yield 'a month without a year' => ['<Month>3</Month><Number>1</Number>', new StatedIssue(number: '1')];
        yield 'words for a year' => ['<Year>MMXIX</Year><Number>1</Number>', new StatedIssue(number: '1')];
        yield 'a number that is not whole' => ['<Number>012.5</Number>', new StatedIssue(number: '12.5')];
        yield 'number zero' => ['<Number>0</Number>', new StatedIssue(number: '0')];
        yield 'manga that is read from left to right' => ['<Manga>Yes</Manga><Number>1</Number>', new StatedIssue(number: '1', isChapter: true)];
        yield 'the direction alone' => ['<Manga>YesAndRightToLeft</Manga>', new StatedIssue(rightToLeft: true, isChapter: true)];
        yield 'no manga' => ['<Manga>No</Manga>', null];
        yield 'spaces of other scripts' => ["<Series>\u{3000}</Series><Title>\u{2003}\u{200B}</Title>", null];
        yield 'letters that are written in two signs' => ["<Series>Bla\u{30A}</Series><Title>Den bla\u{30A} lygte</Title>", new StatedIssue(series: 'Blå', name: 'Den blå lygte')];
        yield 'line breaks' => ["<Title>\n  Den\t gyldne&#13;\n kahyt </Title>", new StatedIssue(name: 'Den gyldne kahyt')];
        yield 'marked text' => ['<Title><![CDATA[Sofus & <Bill>]]></Title>', new StatedIssue(name: 'Sofus & <Bill>')];
        yield 'a long title' => ['<Title>' . str_repeat('ø', 501) . '</Title>', new StatedIssue(name: str_repeat('ø', 500))];
        yield 'the first of two' => ['<Number>1</Number><Number>2</Number>', new StatedIssue(number: '1')];
    }

    #[DataProvider('refused')]
    public function testDamagedAndHostileTextSaysNothing(string $xml): void
    {
        self::assertNull(new ComicInfoReader()->read($xml));
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        $issue = '<ComicInfo><Series>Sample Tales</Series><Number>1</Number>';
        yield 'nothing' => [''];
        yield 'no XML' => ["PK\x03\x04"];
        yield 'cut off' => [$issue];
        yield 'an entity that nobody declared' => [$issue . '<Title>&title;</Title></ComicInfo>'];
        yield 'bytes that are no text' => [$issue . "<Title>\xFF\xFE</Title></ComicInfo>"];
        yield 'another document' => ['<metadata><Series>Sample Tales</Series></metadata>'];
        yield 'more than a megabyte' => [$issue . '<Summary>' . str_repeat('a', 1024 ** 2) . '</Summary></ComicInfo>'];
        yield 'an entity' => ['<!DOCTYPE ComicInfo [<!ENTITY series "Sample Tales">]><ComicInfo><Series>&series;</Series></ComicInfo>'];
        yield 'a file of the server' => ['<!DOCTYPE ComicInfo [<!ENTITY series SYSTEM "file:///etc/hostname">]><ComicInfo><Series>&series;</Series></ComicInfo>'];
        yield 'an entity that grows' => [
            '<!DOCTYPE ComicInfo [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;"><!ENTITY c "&b;&b;&b;&b;&b;&b;&b;&b;">]><ComicInfo><Series>&c;</Series></ComicInfo>',
        ];
    }
}
