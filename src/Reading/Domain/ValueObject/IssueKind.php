<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

/** What an issue is, which its first file decided. It says how the issue is ordered and named, and whether its words are read. */
enum IssueKind: string
{
    /** A magazine, a newspaper or any other PDF. */
    case Magazine = 'magazine';
    /** An archive with a picture for each page. */
    case Comic = 'comic';
}
