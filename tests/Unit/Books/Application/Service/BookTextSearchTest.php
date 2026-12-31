<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Application\Service;

use App\Books\Application\Port\BookCatalogReadInterface;
use App\Books\Application\Port\BookFileResolverInterface;
use App\Books\Application\Port\BookTextsInterface;
use App\Books\Application\Port\PassageSearchInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Application\Query\PlacedFind;
use App\Books\Application\Service\BookTextSearch;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookLayout;
use App\Books\Domain\ValueObject\Section;
use App\Books\Domain\ValueObject\SectionText;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookTextSearchTest extends TestCase
{
    /** @param list<string> $words from which a text is drawn */
    #[DataProvider('texts')]
    public function testEveryWordOfABookIsListedOnceInItsOrder(array $words): void
    {
        mt_srand(3);
        $text = '';
        $blocks = [0];
        for ($index = 1; $index <= 6000; ++$index) {
            $text .= $words[mt_rand(0, count($words) - 1)] . ' ';
            if ($index % 97 === 0) {
                $blocks[] = mb_strlen($text);
            }
        }
        $starts = [];
        for ($at = -1; ($at = mb_strpos(' ' . $text, ' og ', $at + 1)) !== false;) {
            $starts[] = $at;
        }

        $listed = array_merge(...$this->search([new SectionText($text, $blocks)], 'og'));

        self::assertSame($starts, array_column($listed, 0));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function texts(): iterable
    {
        $words = ['fyret', 'og', 'havnen', 'natten', 'stille', 'var', 'der', 'ikke', 'skibet', 'kaptajnen'];
        yield 'in each line' => [$words];
        yield 'now and then' => [[...$words, ...array_map(static fn (int $number): string => 'ord' . chr(97 + $number % 26) . intdiv($number, 26), range(0, 60))]];
    }

    /**
     * @param list<SectionText> $sections
     *
     * @return list<list<array{int, int}>> the words of each find
     */
    private function search(array $sections, string $query): array
    {
        $files = $this->createStub(BookFileResolverInterface::class);
        $layout = new BookLayout(array_map(static fn (SectionText $section): Section => new Section(mb_strlen($section->text)), $sections));
        $files->method('best')->willReturn(new ResolvedBookFile(Uuid::v7(), Uuid::v7(), '/fyr.epub', 'fyr.epub', 'hash', 1, 1, 'hash', BookCondition::Readable, $layout, 'numbering', 1));
        $texts = $this->createStub(BookTextsInterface::class);
        $numbers = range(1, count($sections));
        $texts->method('of')->willReturn(array_combine($numbers, $sections));
        $search = new BookTextSearch($this->createStub(PassageSearchInterface::class), $files, $texts, $this->createStub(BookCatalogReadInterface::class));
        $found = $search->inBook(new PublicId(), SearchOptions::create($query, 10_000, 0), LibraryReadScope::unrestricted());

        return array_map(static fn (PlacedFind $placed): array => $placed->find->words, $found->getItems());
    }
}
