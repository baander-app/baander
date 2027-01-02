<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Application\Exception;

use App\Reading\Application\Exception\BookmarkHasNoColorException;
use App\Reading\Application\Exception\InvalidIssueCorrectionException;
use App\Reading\Application\Exception\IssueNotReadableException;
use App\Reading\Application\Exception\LastIssueCopyException;
use App\Reading\Application\Exception\PageOutsideIssueException;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Exception\TooManyMarksException;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Shared\Domain\Model\PublicId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatableInterface;

/** The console prints an exception's English message, and the API answers it in the language of the request. */
final class ReadingErrorTranslationTest extends TestCase
{
    /** @return iterable<string, array{\Throwable&TranslatableInterface}> */
    public static function exceptions(): iterable
    {
        $id = new PublicId();
        yield 'unknown publication' => [ReadingNotFoundException::publication($id)];
        yield 'unknown issue' => [ReadingNotFoundException::issue($id)];
        yield 'unknown copy' => [ReadingNotFoundException::copy($id)];
        yield 'only copy' => [new LastIssueCopyException()];
        yield 'unreadable' => [new IssueNotReadableException(CopyCondition::Damaged)];
        yield 'unknown mark' => [ReadingNotFoundException::mark($id)];
        yield 'a color on a bookmark' => [new BookmarkHasNoColorException()];
        yield 'no such page' => [new PageOutsideIssueException(1234)];
        yield 'too many marks' => [new TooManyMarksException()];
        foreach (['date', 'week', 'number', 'year', 'title', 'name', 'language', 'nothing', 'two_titles', 'other_library', 'other_kind', 'same_issue'] as $reason) {
            yield $reason => [InvalidIssueCorrectionException::because($reason)];
        }
    }

    #[DataProvider('exceptions')]
    public function testTheEnglishCatalogSaysWhatTheConsoleSaysAndTheOthersTranslateIt(\Throwable&TranslatableInterface $exception): void
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $catalogs = dirname(__DIR__, 5) . '/translations/reading+intl-icu.';
        foreach (['en', 'da', 'th'] as $locale) {
            $translator->addResource('yaml', $catalogs . $locale . '.yaml', $locale, 'reading+intl-icu');
        }

        self::assertSame($exception->getMessage(), $exception->trans($translator, 'en'));
        foreach (['da', 'th'] as $locale) {
            self::assertNotSame($exception->getMessage(), $exception->trans($translator, $locale));
            self::assertStringNotContainsString('errors.', $exception->trans($translator, $locale));
        }
    }
}
