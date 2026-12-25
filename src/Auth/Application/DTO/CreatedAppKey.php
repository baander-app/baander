<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

use App\Auth\Domain\Model\AppKey;
use App\Auth\Domain\Model\AppKeySecret;

/** A new app key with its secret, which nothing returns again. */
final readonly class CreatedAppKey
{
    public function __construct(
        public AppKey $key,
        #[\SensitiveParameter]
        public AppKeySecret $secret,
    ) {
    }
}
