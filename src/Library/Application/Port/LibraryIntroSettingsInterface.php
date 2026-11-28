<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface LibraryIntroSettingsInterface
{
    /** @return array{libraryId: Uuid, enabled: bool} */
    public function read(string $identifier): array;

    /** @return array{libraryId: Uuid, enabled: bool} */
    public function update(string $identifier, bool $enabled): array;
}
