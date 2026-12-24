<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller\Subsonic;

/** A failure with its number in the Subsonic protocol. */
final class SubsonicError extends \RuntimeException
{
    public const int GENERIC = 0;
    public const int MISSING_PARAMETER = 10;
    public const int WRONG_CREDENTIALS = 40;
    public const int AUTHENTICATION_NOT_SUPPORTED = 42;
    public const int CONFLICTING_AUTHENTICATION = 43;
    public const int NOT_AUTHORIZED = 50;
    public const int NOT_FOUND = 70;

    public static function notFound(): self
    {
        return new self('Requested data was not found.', self::NOT_FOUND);
    }
}
