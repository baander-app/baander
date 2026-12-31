<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Application\Command;

use App\Books\Application\Command\BookChange;
use App\Books\Application\Exception\InvalidBookCorrectionException;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\BookField;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookChangeTest extends TestCase
{
    public function testAFieldThatIsLeftOutStaysAndAnEmptyOneIsEmptied(): void
    {
        $current = new BookFacts('Fyrmesteren', ['Ghita Nørby'], 'Havnen', '2', 2019);

        $change = new BookChange(['authors' => [' Ove Sprogøe ', '', 'Ove Sprogøe'], 'seriesNumber' => '3']);
        self::assertEquals(new BookFacts('Fyrmesteren', ['Ove Sprogøe'], 'Havnen', '3', 2019), $change->applyTo($current));
        self::assertSame([BookField::Authors, BookField::Series], $change->changedFields());

        self::assertEquals(new BookFacts('Fyrmesteren', [], null, null, 2019), new BookChange(['authors' => null, 'series' => ' '])->applyTo($current));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'nothing' => [[], 'Give at least one field to correct.'];
        yield 'an empty title' => [['title' => ' '], 'A title cannot be empty.'];
        yield 'a title without a visible character' => [['title' => "\u{200B}"], 'A name needs a visible character and cannot hold a control character.'];
        yield 'a line break' => [['authors' => ["Ghita\nNørby"]], 'A name needs a visible character and cannot hold a control character.'];
        yield 'a long name' => [['series' => str_repeat('ø', 501)], 'A text is longer than 500 characters.'];
        yield 'a number without a series' => [['series' => null, 'seriesNumber' => '3'], 'A number needs a series.'];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('refused')]
    public function testRefuses(array $fields, string $message): void
    {
        $this->expectException(InvalidBookCorrectionException::class);
        $this->expectExceptionMessage($message);

        new BookChange($fields)->applyTo(new BookFacts('Fyrmesteren', series: 'Havnen', number: '2'));
    }
}
