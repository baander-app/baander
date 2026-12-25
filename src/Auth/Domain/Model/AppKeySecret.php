<?php

declare(strict_types=1);

namespace App\Auth\Domain\Model;

use Random\Randomizer;

/**
 * The key itself: 125 random bits as 25 characters in five groups, which a member can type on a
 * phone or a TV. The alphabet is Crockford's base 32 in lower case, without i, l, o and u.
 *
 * Its hash needs no salt and no slow hasher, because nobody can guess the key (NIST SP 800-63B asks
 * for them below 112 bits).
 */
final readonly class AppKeySecret
{
    private const string ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';
    private const int GROUPS = 5;
    private const int GROUP_LENGTH = 5;
    private const string PATTERN = '/\A[' . self::ALPHABET . ']{' . self::GROUP_LENGTH . '}(?:-[' . self::ALPHABET . ']{' . self::GROUP_LENGTH . '}){' . (self::GROUPS - 1) . '}\z/D';

    /** Five groups of about five characters, with a digit to tell them from a passphrase of five words. */
    private const string MISTYPED = '/\A(?=.*\d)\s*[a-z0-9]{4,6}(?:[-\s][a-z0-9]{4,6}){4}\s*\z/iD';

    private function __construct(#[\SensitiveParameter] private string $key)
    {
    }

    public static function generate(): self
    {
        $characters = new Randomizer()->getBytesFromString(self::ALPHABET, self::GROUPS * self::GROUP_LENGTH);

        return new self(implode('-', str_split($characters, self::GROUP_LENGTH)));
    }

    /** The presented text as a key, or null when no key has this form. */
    public static function tryFrom(#[\SensitiveParameter] string $presented): ?self
    {
        return preg_match(self::PATTERN, $presented) === 1 ? new self($presented) : null;
    }

    /** Whether the text is a key, or one that a person copied wrongly, rather than a password of its own. */
    public static function resembles(#[\SensitiveParameter] string $presented): bool
    {
        return preg_match(self::PATTERN, $presented) === 1 || preg_match(self::MISTYPED, $presented) === 1;
    }

    public function toString(): string
    {
        return $this->key;
    }

    public function hash(): string
    {
        return hash('sha256', $this->key);
    }
}
