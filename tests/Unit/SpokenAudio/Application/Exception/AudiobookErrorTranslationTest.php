<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Application\Exception;

use App\Shared\Domain\Model\PublicId;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Exception\InvalidBookCorrectionException;
use App\SpokenAudio\Application\Exception\NoFileLeftException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatableInterface;

/** The console prints an exception's English message, and the API answers it in the language of the request. */
final class AudiobookErrorTranslationTest extends TestCase
{
    /** @return iterable<string, array{\Throwable&TranslatableInterface}> */
    public static function exceptions(): iterable
    {
        $id = new PublicId();
        yield 'unknown book' => [AudiobookNotFoundException::book($id)];
        yield 'unknown file' => [AudiobookNotFoundException::file($id)];
        yield 'no file left' => [new NoFileLeftException()];
        foreach (['nothing', 'title', 'year', 'place', 'same_book', 'other_library', 'no_files', 'cover'] as $reason) {
            yield $reason => [InvalidBookCorrectionException::because($reason)];
        }
    }

    #[DataProvider('exceptions')]
    public function testTheEnglishCatalogSaysWhatTheConsoleSaysAndTheOthersTranslateIt(\Throwable&TranslatableInterface $exception): void
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $catalogs = dirname(__DIR__, 5) . '/translations/spoken_audio+intl-icu.';
        foreach (['en', 'da', 'th'] as $locale) {
            $translator->addResource('yaml', $catalogs . $locale . '.yaml', $locale, 'spoken_audio+intl-icu');
        }

        self::assertSame($exception->getMessage(), $exception->trans($translator, 'en'));
        foreach (['da', 'th'] as $locale) {
            self::assertNotSame($exception->getMessage(), $exception->trans($translator, $locale));
            self::assertStringNotContainsString('errors.', $exception->trans($translator, $locale));
        }
    }
}
