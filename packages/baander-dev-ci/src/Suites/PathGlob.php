<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use InvalidArgumentException;

/**
 * A repository path pattern with the meaning GitHub's `paths` filters give it: `*` matches any
 * characters but `/`, `**` matches any characters, and `**` followed by `/` also matches no
 * directory at all. The pattern matches the whole path; a directory is claimed as `dir/**`.
 * `?`, `+`, character classes and negation are refused, because GitHub reads `?` and `+` as
 * quantifiers.
 */
final readonly class PathGlob
{
    private string $expression;

    public function __construct(public string $pattern)
    {
        $segments = explode('/', $pattern);
        if (
            $pattern === ''
            || preg_match('~[?+\[\]!\\\\\x00-\x20\x7f]|\*{3}~', $pattern) === 1
            || in_array('', $segments, true)
            || array_intersect($segments, ['.', '..']) !== []
        ) {
            throw new InvalidArgumentException('Invalid path pattern: ' . $pattern);
        }
        $this->expression = '~^' . self::translate($pattern) . '$~D';
    }

    public function matches(string $path): bool
    {
        return preg_match($this->expression, $path) === 1;
    }

    private static function translate(string $pattern): string
    {
        $expression = '';
        $length = strlen($pattern);
        for ($at = 0; $at < $length;) {
            if (str_starts_with(substr($pattern, $at), '**/')) {
                $expression .= '(?:.*/)?';
                $at += 3;
            } elseif (str_starts_with(substr($pattern, $at), '**')) {
                $expression .= '.*';
                $at += 2;
            } elseif ($pattern[$at] === '*') {
                $expression .= '[^/]*';
                $at++;
            } else {
                $expression .= preg_quote($pattern[$at], '~');
                $at++;
            }
        }
        return $expression;
    }
}
