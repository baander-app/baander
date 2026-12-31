<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PdfPageWords
{
    /**
     * @param list<array{text: string, box: array{int, int, int, int}, line: int, block: int}> $words as PageWordsInterface describes them;
     *                                                                                                none when the outcome is not `Done`
     */
    public function __construct(public DocumentOutcome $outcome, public array $words = [])
    {
    }
}
