<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface IssuePageTextInterface
{
    /** Empty for a page without words. */
    public function of(Uuid $copy, int $page): string;

    /**
     * The words that were recognized on a page.
     *
     * @return list<array{text: string, box: array{int, int, int, int}, line: int, block: int}>|null null when the file has the text of the page, or no text is stored
     */
    public function recognized(Uuid $copy, int $page): ?array;
}
