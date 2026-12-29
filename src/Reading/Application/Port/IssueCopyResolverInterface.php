<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface IssueCopyResolverInterface
{
    /**
     * The best of the issue's files that are there: a readable one before the others, then one with
     * a text layer, then the larger, then the older. Null when no file is there, when the issue lies
     * outside the scope, and when it does not exist.
     */
    public function best(PublicId $issue, LibraryReadScope $scope): ?ResolvedIssueCopy;
}
