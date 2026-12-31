<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Domain\Service;

use App\Books\Domain\Service\Finds;
use App\Books\Domain\ValueObject\Find;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\ReadableText;
use App\Books\Domain\ValueObject\SearchPassage;
use App\Books\Domain\ValueObject\SectionText;
use App\Shared\Domain\ValueObject\SearchedWords;
use Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FindsTest extends TestCase
{
    private const string FILLER = 'Der skete ikke noget særligt den dag, og ingen kom forbi. ';

    public function testEachWordIsAFindWithItsPlaceAndTheLineAroundIt(): void
    {
        $text = "Fyr\u{AD}tårnet stod der. " . str_repeat(self::FILLER, 3) . 'Så blinkede fyrtårnet.';
        $finds = self::find($text, 'fyrtaarnet', start: 1000);

        self::assertCount(2, $finds);
        self::assertEquals(new Place(3, 1000), $finds[0]->place());
        self::assertSame(["Fyr\u{AD}tårnet", 'fyrtårnet'], self::words($text, $finds, 1000));
        self::assertSame('Fyrtårnet', array_column(array_filter($finds[0]->line->pieces, static fn (array $piece): bool => $piece['match']), 'text')[0]);
    }

    public function testWordsThatOneLineShowsAreOneFind(): void
    {
        $text = 'Skibet gik ud, og skibet kom hjem. ' . str_repeat(self::FILLER, 3) . 'Skibet sank.';

        self::assertSame([2, 1], array_map(static fn (Find $find): int => count($find->words), self::find($text, 'skibet')));
    }

    public function testOfSeveralTermsOnlyTheFindsWithTheMostOfThemCount(): void
    {
        $text = 'Skibet lå stille. ' . str_repeat(self::FILLER, 3) . 'Kaptajnen kom om bord på skibet. ' . str_repeat(self::FILLER, 3) . 'Kaptajnen sov.';

        self::assertSame(['Kaptajnen', 'skibet'], self::words($text, self::find($text, 'skibet kaptajnen')));
    }

    public function testTermsThatStandApartAreFoundAtTheFirstOfThem(): void
    {
        $text = 'Skibet lå stille. ' . str_repeat(self::FILLER, 3) . 'Kaptajnen sov. ' . str_repeat(self::FILLER, 3) . 'Skibet sejlede.';

        self::assertSame(['Skibet'], self::words($text, self::find($text, 'skibet kaptajnen')));
    }

    public function testAPhraseReachesOverTheEndOfAParagraph(): void
    {
        $text = 'Han gik til havnen.Der var stille.';

        self::assertSame(['havnen.Der'], self::words($text, self::find($text, '"havnen. der"', blocks: [0, 19])));
    }

    public function testAccentsMakeNoDifferenceAndStandInTheLine(): void
    {
        $text = "L\u{2019}été på en cafe\u{301} i \u{c5}rhus. Resumé følger.";

        foreach (['ete' => 'été', 'cafe' => "cafe\u{301}", 'CAFÉ' => "cafe\u{301}", 'resume' => 'Resumé', 'århus' => 'Århus', 'aarhus' => 'Århus'] as $query => $stands) {
            $finds = self::find($text, $query);
            self::assertSame([$stands], self::words($text, $finds), $query);
            $matches = array_filter($finds[0]->line->pieces, static fn (array $piece): bool => $piece['match']);
            self::assertSame([Normalizer::normalize($stands)], array_column($matches, 'text'));
        }
        self::assertSame([], self::find($text, 'arhus'), 'å is a letter of its own.');
    }

    /** @param list<string> $words */
    #[DataProvider('unspacedTexts')]
    public function testWordsAreFoundInTextsWithoutSpaces(string $text, string $query, array $words): void
    {
        self::assertSame($words, self::words($text, self::find($text, $query)));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function unspacedTexts(): iterable
    {
        yield 'Japanese' => ['昨日の夜は東京駅で友達に会いました。', '東京', ['東京']];
        yield 'the whole word alone' => ['昨日の夜は東京駅で友達に会いました。', '東京駅', ['東京駅']];
        yield 'one character' => ['東京は雨だった。', '雨', ['雨']];
        yield 'in quotation marks' => ['昨日の夜は東京駅で友達に会いました。', '"友達"', ['友達']];
        yield 'Chinese' => ['我昨天在北京大学看见了他。', '大学', ['大学']];
        yield 'Thai' => ['เมื่อคืนคุณอยู่ที่ไหน', 'คุณ', ['คุณ']];
        yield 'Thai with a vowel of two characters' => ['ฉันดื่มน้ำเย็น', 'น้ำ', ['น้ำ']];
        yield 'Lao' => ['ຂ້ອຍກັບບ້ານ', 'ບ້ານ', ['ບ້ານ']];
        yield 'Khmer' => ['ខ្ញុំទៅផ្ទះ', 'ផ្ទះ', ['ផ្ទះ']];
        yield 'Burmese' => ['ကျွန်တော်အိမ်ပြန်မယ်', 'အိမ်', ['အိမ်']];
        yield 'Korean with a particle' => ['어제 서울에서 친구를 만났다.', '서울', ['서울']];
        yield 'Korean from a Mac' => [(string) Normalizer::normalize('어제 서울에서 만났다.', Normalizer::FORM_D), '서울', [(string) Normalizer::normalize('서울', Normalizer::FORM_D)]];
        yield 'a Latin word between them' => ['東京tower前', 'tower', ['tower']];
        yield 'a Danish word stays whole' => ['Ved havnefogeden', 'fogeden', []];
    }

    public function testWordsThatThePassageBeforeListedAreLeftOut(): void
    {
        $text = 'Skibet gik ud, og skibet kom hjem. ' . str_repeat(self::FILLER, 3) . 'Skibet sank.';
        $first = self::find($text, 'skibet', start: 500, listed: [500]);

        self::assertSame(['skibet', 'Skibet'], self::words($text, $first, 500));
        $line = array_column($first[0]->line->pieces, 'text');
        self::assertStringContainsString('kom hjem', implode('', $line));
        self::assertCount(1, self::find($text, 'skibet', start: 500, listed: [500, 518]));
    }

    public function testAWordThatBeginsAParagraphIsAWord(): void
    {
        self::assertCount(1, self::find('Slut medUgle kom', '"ugle"', blocks: [0, 8]));
        self::assertSame([], self::find('Slut medUgle kom', '"ugle"'));
    }

    /**
     * @param list<int> $blocks
     * @param list<int> $listed
     *
     * @return list<Find>
     */
    private static function find(string $text, string $query, int $start = 0, array $blocks = [], array $listed = []): array
    {
        $passage = new SearchPassage($start, $start + mb_strlen($text), ReadableText::of(new SectionText($text, $blocks)));

        return Finds::in($passage, 3, SearchedWords::in($query), array_fill_keys($listed, true));
    }

    /**
     * @param list<Find> $finds
     *
     * @return list<string> what stands at the places of the words
     */
    private static function words(string $text, array $finds, int $start = 0): array
    {
        $words = array_map(static fn (Find $find): array => $find->words, $finds);

        return array_map(static fn (array $word): string => mb_substr($text, $word[0] - $start, $word[1] - $word[0]), array_merge(...$words));
    }
}
