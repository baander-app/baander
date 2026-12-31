<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

/** The tokens of CSS Syntax 3. A comment stays one, because it keeps the tokens beside it apart. */
enum StyleTokenKind
{
    case Ident;
    /** The name before an opening parenthesis, which belongs to it. */
    case Function;
    case AtKeyword;
    case Hash;
    case String;
    case Url;
    case Number;
    case Percentage;
    case Dimension;
    case Delimiter;
    case Space;
    case Comment;
    case Colon;
    case Semicolon;
    case Comma;
    case Open;
    case Close;
    /** `<!--` and `-->`, which have a meaning between the rules of a sheet alone. */
    case HtmlComment;
    /** A cut string or address, or a backslash that escapes nothing. */
    case Broken;
}
