<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

/** What a rule styles, as far as the size of the text depends on it: the client sets the size of the root. */
enum StyleSubject
{
    case Root;
    case Body;
    case Other;

    private const string ROOT = '/^(?:html|:root)(?![\w-])[^\s>+~]*$/i';
    private const string BODY = '/(?:^|[\s>])body(?![\w-])[^\s>+~]*$/i';

    public static function of(string $selector): self
    {
        return match (true) {
            preg_match(self::ROOT, $selector) === 1 => self::Root,
            preg_match(self::BODY, $selector) === 1 => self::Body,
            default => self::Other,
        };
    }
}
