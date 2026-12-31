<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Reading\Domain\ValueObject\Passage;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\MarkText;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class AddHighlightCommand
{
    /** In characters. */
    public const int MAX_TEXT_LENGTH = MarkText::MAX_PASSAGE_LENGTH;

    public const int MAX_LINES = Passage::MAX_LINES;

    /**
     * @param string                          $text  with a visible character
     * @param string                          $color the value of a MarkColor
     * @param list<array{int, int, int, int}> $lines
     */
    public function __construct(
        public Uuid $member,
        public PublicId $issue,
        public LibraryReadScope $scope,
        public int $page,
        public string $text,
        public string $color,
        public array $lines,
        public string $note,
    ) {
    }
}
