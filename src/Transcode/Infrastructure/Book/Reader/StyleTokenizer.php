<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

/** Reads a style sheet into tokens as CSS Syntax 3 describes it, byte by byte: every byte of a character beyond ASCII can stand in a name. */
final class StyleTokenizer
{
    private const string ESCAPE = '\\\\(?:[0-9a-fA-F]{1,6}[ \t\n]?|[^\n0-9a-fA-F])';
    private const string IN_NAME = '(?:[a-zA-Z0-9_\x80-\xFF-]++|' . self::ESCAPE . ')';
    private const string NAME = '(?:--|-?(?:[a-zA-Z_\x80-\xFF]|' . self::ESCAPE . '))' . self::IN_NAME . '*+';
    private const string NUMBER = '[+-]?(?:\d*\.\d+|\d+)(?:[eE][+-]?\d+)?';

    private const string AT = '~\G@(' . self::NAME . ')~';
    private const string HASH = '~\G#(' . self::IN_NAME . '++)~';
    private const string WORD = '~\G(' . self::NAME . ')(\(?)~';
    private const string NUMERIC = '~\G(' . self::NUMBER . ')(%|' . self::NAME . ')?~';
    private const string DOUBLE_QUOTED = '~\G"((?:[^"\\\\\n]++|\\\\\n|' . self::ESCAPE . ')*+)("|\z)?~';
    private const string SINGLE_QUOTED = '~\G\'((?:[^\'\\\\\n]++|\\\\\n|' . self::ESCAPE . ')*+)(\'|\z)?~';
    private const string UNQUOTED_URL = '~\G[ \t\n]*+((?:[^"\'()\\\\ \t\n\x00-\x08\x0B\x0E-\x1F\x7F]++|' . self::ESCAPE . ')*+)[ \t\n]*+(?:\)|\z)~';

    /** What is left of an address that is none: up to a parenthesis that no backslash escapes. */
    private const string BROKEN_URL = '~\G(?:[^)\\\\]++|\\\\.)*+\)?~s';

    /** @return list<StyleToken> */
    public static function read(string $css): array
    {
        $css = str_replace(["\r\n", "\r", "\f", "\0"], ["\n", "\n", "\n", "\u{FFFD}"], $css);
        $length = strlen($css);
        $tokens = [];
        $at = 0;
        while ($at < $length) {
            [$token, $size] = self::next($css, $at);
            $tokens[] = $token;
            $at += $size;
        }

        return $tokens;
    }

    /**
     * The ids that addresses among the tokens name, such as `mask` in `url(#mask)`. A string is taken for an address, too.
     *
     * @param list<StyleToken> $tokens
     *
     * @return list<string>
     */
    public static function parts(array $tokens): array
    {
        $ids = [];
        foreach ($tokens as $token) {
            if (($token->kind === StyleTokenKind::Url || $token->kind === StyleTokenKind::String) && str_starts_with($token->value, '#')) {
                $ids[] = substr($token->value, 1);
            }
        }

        return $ids;
    }

    /** @return array{StyleToken, int} the token and the bytes that it takes */
    private static function next(string $css, int $at): array
    {
        $byte = $css[$at];

        return match (true) {
            $byte === ' ', $byte === "\n", $byte === "\t" => [new StyleToken(StyleTokenKind::Space), strspn($css, " \n\t", $at)],
            $byte === '"', $byte === "'" => self::string($css, $at),
            $byte === '#' && preg_match(self::HASH, $css, $match, 0, $at) === 1 => [new StyleToken(StyleTokenKind::Hash, self::plain($match[1])), strlen($match[0])],
            $byte === '@' && preg_match(self::AT, $css, $match, 0, $at) === 1 => [new StyleToken(StyleTokenKind::AtKeyword, self::plain($match[1])), strlen($match[0])],
            str_contains('0123456789.+-', $byte) && preg_match(self::NUMERIC, $css, $match, 0, $at) === 1 => self::numeric($match),
            $byte === '/' && ($css[$at + 1] ?? '') === '*' => [new StyleToken(StyleTokenKind::Comment), (strpos($css, '*/', $at + 2) ?: strlen($css)) + 2 - $at],
            $byte === '-' && substr_compare($css, '-->', $at, 3) === 0 => [new StyleToken(StyleTokenKind::HtmlComment, '-->'), 3],
            $byte === '<' && substr_compare($css, '<!--', $at, 4) === 0 => [new StyleToken(StyleTokenKind::HtmlComment, '<!--'), 4],
            preg_match(self::WORD, $css, $match, 0, $at) === 1 => self::word($css, $at, $match),
            default => [new StyleToken(self::kindOf($byte), $byte), 1],
        };
    }

    private static function kindOf(string $byte): StyleTokenKind
    {
        return match ($byte) {
            ':' => StyleTokenKind::Colon,
            ';' => StyleTokenKind::Semicolon,
            ',' => StyleTokenKind::Comma,
            '(', '[', '{' => StyleTokenKind::Open,
            ')', ']', '}' => StyleTokenKind::Close,
            '\\' => StyleTokenKind::Broken,
            default => StyleTokenKind::Delimiter,
        };
    }

    /**
     * @param array<int, string> $match
     *
     * @return array{StyleToken, int}
     */
    private static function numeric(array $match): array
    {
        $unit = $match[2] ?? '';
        $token = match ($unit) {
            '' => new StyleToken(StyleTokenKind::Number, $match[1]),
            '%' => new StyleToken(StyleTokenKind::Percentage, $match[1]),
            default => new StyleToken(StyleTokenKind::Dimension, $match[1], self::plain($unit)),
        };

        return [$token, strlen($match[0])];
    }

    /** @return array{StyleToken, int} */
    private static function string(string $css, int $at): array
    {
        preg_match($css[$at] === '"' ? self::DOUBLE_QUOTED : self::SINGLE_QUOTED, $css, $match, 0, $at);
        // Its end is missing where a line ends in it.
        $token = isset($match[2]) ? new StyleToken(StyleTokenKind::String, self::plain($match[1])) : new StyleToken(StyleTokenKind::Broken);

        return [$token, strlen($match[0] ?? $css[$at])];
    }

    /**
     * @param array<int, string> $match
     *
     * @return array{StyleToken, int}
     */
    private static function word(string $css, int $at, array $match): array
    {
        $name = self::plain($match[1]);
        $size = strlen($match[0]);
        if ($match[2] === '') {
            return [new StyleToken(StyleTokenKind::Ident, $name), $size];
        }
        if (strtolower($name) !== 'url' || preg_match('~\G[ \t\n]*+["\']~', $css, $quote, 0, $at + $size) === 1) {
            return [new StyleToken(StyleTokenKind::Function, $name), $size];
        }
        if (preg_match(self::UNQUOTED_URL, $css, $url, 0, $at + $size) === 1) {
            return [new StyleToken(StyleTokenKind::Url, self::plain($url[1])), $size + strlen($url[0])];
        }
        preg_match(self::BROKEN_URL, $css, $rest, 0, $at + $size);

        return [new StyleToken(StyleTokenKind::Broken), $size + strlen($rest[0] ?? '')];
    }

    private static function plain(string $escaped): string
    {
        return str_contains($escaped, '\\')
            ? (string) preg_replace_callback('/\\\\(?:([0-9a-fA-F]{1,6})[ \t\n]?|\n|(.))/s', self::unescaped(...), $escaped)
            : $escaped;
    }

    /** @param array<int, string> $match */
    private static function unescaped(array $match): string
    {
        if (($match[1] ?? '') === '') {
            return $match[2] ?? '';
        }
        $code = (int) hexdec($match[1]);
        $character = $code === 0 ? false : mb_chr($code, 'UTF-8');

        return $character === false ? "\u{FFFD}" : $character;
    }
}
