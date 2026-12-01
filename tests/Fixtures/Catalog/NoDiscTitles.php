<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Catalog;

use App\Catalog\Application\Service\DiscTitleAvailability;
use App\Catalog\Domain\Repository\DiscTitleBindingRepositoryInterface;
use App\Library\Application\Port\LibraryDiscBackupsInterface;

/** For tests of file-backed Videos: no Video is bound to a disc title. */
trait NoDiscTitles
{
    private function noDiscTitles(): DiscTitleAvailability
    {
        return new DiscTitleAvailability(
            $this->createStub(DiscTitleBindingRepositoryInterface::class),
            $this->createStub(LibraryDiscBackupsInterface::class),
        );
    }
}
