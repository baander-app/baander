<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Application\Exception;

use App\Books\Application\Exception\BookChangedException;
use App\Books\Application\Exception\BookNotReadableException;
use App\Books\Application\Exception\BookNotReadyException;
use App\Books\Application\Exception\BooksNotFoundException;
use App\Books\Application\Exception\InvalidBookCorrectionException;
use App\Books\Application\Exception\InvalidBookMarkException;
use App\Books\Application\Exception\LastBookFileException;
use App\Books\Application\Exception\PlaceOutsideBookException;
use App\Books\Application\Exception\TooManyMarksException;
use App\Books\Application\Exception\WordsTooCommonException;
use App\Books\Domain\ValueObject\BookCondition;
use App\Shared\Domain\Model\PublicId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatableInterface;

/** The console prints an exception's English message, and the API answers it in the language of the request. */
final class BookErrorTranslationTest extends TestCase
{
    /** @return iterable<string, array{\Throwable&TranslatableInterface}> */
    public static function exceptions(): iterable
    {
        $id = new PublicId();
        yield 'unknown book' => [BooksNotFoundException::book($id)];
        yield 'unknown file' => [BooksNotFoundException::file($id)];
        yield 'unknown mark' => [BooksNotFoundException::mark($id)];
        yield 'protected' => [new BookNotReadableException(BookCondition::Protected)];
        yield 'damaged' => [new BookNotReadableException(BookCondition::Damaged)];
        yield 'not ready' => [new BookNotReadyException()];
        yield 'no such place' => [new PlaceOutsideBookException(3, 12345)];
        yield 'too many marks' => [new TooManyMarksException()];
        yield 'another text' => [new BookChangedException()];
        yield 'too common' => [new WordsTooCommonException()];
        yield 'only file' => [new LastBookFileException()];
        foreach (['bookmark_has_no_color', 'passage_without_text', 'passage_too_long'] as $reason) {
            yield $reason => [InvalidBookMarkException::because($reason)];
        }
        foreach (['nothing', 'title', 'text', 'length', 'number', 'other_library', 'same_book'] as $reason) {
            yield $reason => [InvalidBookCorrectionException::because($reason)];
        }
    }

    #[DataProvider('exceptions')]
    public function testTheEnglishCatalogSaysWhatTheConsoleSaysAndTheOthersTranslateIt(\Throwable&TranslatableInterface $exception): void
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $catalogs = dirname(__DIR__, 5) . '/translations/books+intl-icu.';
        foreach (['en', 'da', 'th'] as $locale) {
            $translator->addResource('yaml', $catalogs . $locale . '.yaml', $locale, 'books+intl-icu');
        }

        self::assertSame($exception->getMessage(), $exception->trans($translator, 'en'));
        foreach (['da', 'th'] as $locale) {
            self::assertNotSame($exception->getMessage(), $exception->trans($translator, $locale));
            self::assertStringNotContainsString('errors.', $exception->trans($translator, $locale));
        }
    }
}
