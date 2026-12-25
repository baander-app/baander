<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Domain\Model;

use App\Auth\Domain\Model\AppKeySecret;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AppKeySecretTest extends TestCase
{
    public function testAGeneratedKeyHasFiveGroupsAndIsReadBack(): void
    {
        $key = AppKeySecret::generate();

        self::assertMatchesRegularExpression('/\A[0-9a-hjkmnp-tv-z]{5}(-[0-9a-hjkmnp-tv-z]{5}){4}\z/D', $key->toString());
        self::assertSame($key->hash(), AppKeySecret::tryFrom($key->toString())?->hash());
        self::assertTrue(AppKeySecret::resembles($key->toString()));
        self::assertNotSame($key->toString(), AppKeySecret::generate()->toString());
    }

    /** @return iterable<string, array{string}> */
    public static function otherTexts(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['X7K2M-9QWER-4TYH8-Z3CVB-N5P6D'];
        yield 'without hyphens' => ['x7k2m9qwer4tyh8z3cvbn5p6d'];
        yield 'four groups' => ['x7k2m-9qwer-4tyh8-z3cvb'];
        yield 'a letter that looks like a digit' => ['x7k2m-9qwer-4tyh8-z3cvb-n5p6l'];
        yield 'a line break at the end' => ["x7k2m-9qwer-4tyh8-z3cvb-n5p6d\n"];
    }

    #[DataProvider('otherTexts')]
    public function testAnyOtherTextIsNoKey(string $presented): void
    {
        self::assertNull(AppKeySecret::tryFrom($presented));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function lookalikes(): iterable
    {
        yield 'upper case and other letters' => ['OILU2-9QWER-4TYH8-Z3CVB-N5P6D', true];
        yield 'blanks for hyphens and around' => [" x7k2m 9qwer 4tyh8 z3cvb n5p6d\n", true];
        yield 'a character left out and one typed twice' => ['x7k2-9qwer-4tyh8-z3cvbb-n5p6d', true];
        yield 'a key without a digit' => ['xqkam-pqwer-htyhy-zscvb-nspcd', true];
        yield 'a passphrase of five words' => ['River-stone-cloud-tiger-apple', false];
        yield 'four groups' => ['x7k2m-9qwer-4tyh8-z3cvb', false];
        yield 'a password without groups' => ['x7k2m9qwer4tyh8z3cvbn5p6d', false];
        yield 'a password with other characters' => ['x7k2m-9qwer-4tyh8-z3cvb-n5p6!', false];
    }

    #[DataProvider('lookalikes')]
    public function testAMistypedKeyIsToldFromAPassword(string $presented, bool $resembles): void
    {
        self::assertSame($resembles, AppKeySecret::resembles($presented));
    }
}
