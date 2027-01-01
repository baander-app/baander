<?php

declare(strict_types=1);

namespace Baander\HttpClient;

enum DownloadRefusal: string
{
    /** The address, or one that it leads to, is none of a public server over HTTPS. */
    case NotPublic = 'not_public';
    case NoAnswer = 'no_answer';
    /** The host answered with another status than success. */
    case Status = 'status';
    case TooLarge = 'too_large';
    case TooManyRedirects = 'too_many_redirects';
}
