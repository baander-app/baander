<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Application\Command;

use App\SpokenAudio\Application\Command\BookChange;
use App\SpokenAudio\Application\Exception\InvalidBookCorrectionException;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\BookField;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @phpstan-import-type Fields from BookChange */
final class BookChangeTest extends TestCase
{
    public function testChangesTheGivenFieldsAndLeavesTheOthers(): void
    {
        $change = new BookChange(['title' => ' Salt Way ', 'authors' => ['Nora Ellis', ' ', 'Nora Ellis'], 'seriesPlace' => '3', 'publisher' => '']);

        self::assertEquals(
            new BookFacts('Salt Way', 'A Journey', ['Nora Ellis'], ['Ian Reed'], 'Tides', '3', 2004, null, 'A road.', 'B0SAMPLE01', '9780000000002'),
            $change->applyTo(self::current()),
        );
        self::assertSame([BookField::Title, BookField::Authors, BookField::Series, BookField::Publisher], $change->changedFields());
    }

    public function testABookWithoutItsSeriesHasNoPlace(): void
    {
        $facts = new BookChange(['series' => null])->applyTo(self::current());

        self::assertSame([null, null], [$facts->series, $facts->place]);
    }

    /** @param Fields $fields */
    #[DataProvider('impossible')]
    public function testRefusesWhatIsNotPossible(array $fields, string $message): void
    {
        $this->expectException(InvalidBookCorrectionException::class);
        $this->expectExceptionMessage($message);

        new BookChange($fields)->applyTo(self::current());
    }

    /** @return iterable<string, array{Fields, string}> */
    public static function impossible(): iterable
    {
        yield 'nothing' => [[], 'at least one field'];
        yield 'no title' => [['title' => ' '], 'title cannot be empty'];
        yield 'a short year' => [['year' => 204], 'four digits'];
        yield 'a place without a series' => [['series' => '', 'seriesPlace' => '3'], 'needs a series'];
    }

    private static function current(): BookFacts
    {
        return new BookFacts('Salt Road', 'A Journey', ['N. Ellis'], ['Ian Reed'], 'Tides', '2', 2004, 'Harbour Press', 'A road.', 'B0SAMPLE01', '9780000000002');
    }
}
