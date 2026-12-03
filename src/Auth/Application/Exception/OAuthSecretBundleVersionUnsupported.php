<?php

declare(strict_types=1);

namespace App\Auth\Application\Exception;

use RuntimeException;

/**
 * A staged OAuth secret bundle whose manifest has a version this release does not read. The
 * message names only the version, so it is safe to show an operator.
 */
final class OAuthSecretBundleVersionUnsupported extends RuntimeException
{
    public const int SUPPORTED_VERSION = 2;

    public function __construct(public readonly int $version)
    {
        parent::__construct(sprintf(
            'The OAuth secret bundle has manifest version %d, and this release reads only version %d. Prepare a new bundle.',
            $version,
            self::SUPPORTED_VERSION,
        ));
    }
}
