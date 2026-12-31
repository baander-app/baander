<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class StyleToken
{
    /**
     * @param string $value what the token says, without its escapes; of a number and what has one, the
     *                      number as it is written
     * @param string $unit  of a dimension
     */
    public function __construct(public StyleTokenKind $kind, public string $value = '', public string $unit = '')
    {
    }

    public function is(StyleTokenKind $kind, string $value): bool
    {
        return $this->kind === $kind && $this->value === $value;
    }

    /** The token as a browser reads it back, whichever way it was written before. */
    public function css(): string
    {
        return match ($this->kind) {
            StyleTokenKind::Ident => self::name($this->value),
            StyleTokenKind::Function => self::name($this->value) . '(',
            StyleTokenKind::AtKeyword => '@' . self::name($this->value),
            StyleTokenKind::Hash => '#' . self::escape($this->value),
            StyleTokenKind::String => self::string($this->value),
            StyleTokenKind::Url => 'url(' . self::string($this->value) . ')',
            StyleTokenKind::Percentage => $this->value . '%',
            StyleTokenKind::Dimension => $this->value . self::unit($this->unit),
            StyleTokenKind::Space => ' ',
            StyleTokenKind::Comment => '/**/',
            StyleTokenKind::Broken => throw new LogicException('A broken token has no form.'),
            default => $this->value,
        };
    }

    /** An escape can name characters that XML does not allow, so these stay escapes. */
    public static function string(string $value): string
    {
        return '"' . preg_replace_callback('/["\\\\\x00-\x1F\x7F\x{FFFE}\x{FFFF}]/u', self::escapeMatch(...), $value) . '"';
    }

    private static function name(string $value): string
    {
        if ($value === '-') {
            return '\-';
        }
        $digit = strspn($value, '-', 0, 1);

        return ctype_digit($value[$digit] ?? '')
            ? substr($value, 0, $digit) . self::codePoint($value[$digit]) . self::escape(substr($value, $digit + 1))
            : self::escape($value);
    }

    /** `1` with the unit `e3` would be read as a thousand. */
    private static function unit(string $unit): string
    {
        return preg_match('/^e[+-]?\d/i', $unit) === 1 ? self::codePoint($unit[0]) . self::escape(substr($unit, 1)) : self::name($unit);
    }

    private static function escape(string $value): string
    {
        return (string) preg_replace_callback('/[^\p{L}\p{M}\p{N}_-]/u', self::escapeMatch(...), $value);
    }

    /** @param array<int, string> $match */
    private static function escapeMatch(array $match): string
    {
        return self::codePoint($match[0]);
    }

    private static function codePoint(string $character): string
    {
        return sprintf('\%x ', mb_ord($character, 'UTF-8'));
    }
}
