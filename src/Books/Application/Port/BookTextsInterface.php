<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Books\Domain\ValueObject\SectionText;
use App\Shared\Domain\Model\Uuid;

interface BookTextsInterface
{
    /**
     * The texts of a file by the numbers of their sections.
     *
     * @param list<int>|null $sections null for all of them
     *
     * @return array<int, SectionText>
     */
    public function of(Uuid $file, ?array $sections = null): array;
}
