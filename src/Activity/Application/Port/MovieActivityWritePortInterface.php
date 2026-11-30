<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface MovieActivityWritePortInterface
{
    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function run(Uuid $member, Uuid $movie, callable $operation): mixed;
}
