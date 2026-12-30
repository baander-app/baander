<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use App\Reading\Application\Command\AddHighlightCommand;
use App\Reading\Application\Command\SetBookmarkCommand;
use App\Reading\Interface\Resource\PageMarkResource;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[OA\Schema(
    type: 'object',
    properties: [
        'page' => new OA\Schema(type: 'integer', minimum: 1),
        'text' => new OA\Schema(type: 'string', minLength: 1, maxLength: AddHighlightCommand::MAX_TEXT_LENGTH, description: 'The marked words'),
        'color' => new OA\Schema(type: 'string', enum: PageMarkResource::COLORS),
        'lines' => new OA\Schema(
            type: 'array',
            description: 'The box around the marked words of each line: left, top, right and bottom in ten-thousandths of the page as it is drawn',
            minItems: 1,
            maxItems: AddHighlightCommand::MAX_LINES,
            items: new OA\Schema(type: 'array', minItems: 4, maxItems: 4, items: new OA\Schema(type: 'integer', minimum: 0, maximum: 10000)),
        ),
        'note' => new OA\Schema(type: 'string', nullable: true, maxLength: SetBookmarkCommand::MAX_NOTE_LENGTH),
    ],
    required: ['page', 'text', 'color', 'lines'],
    component: 'HighlightRequest',
)]
final readonly class HighlightRequest
{
    /** @param list<array{int, int, int, int}> $lines */
    public function __construct(
        public int $page,

        #[Assert\Length(max: AddHighlightCommand::MAX_TEXT_LENGTH)]
        #[Assert\Regex(pattern: '/[^\s\p{C}]/u', message: 'The passage has no visible character.')]
        public string $text,

        #[Assert\Choice(choices: PageMarkResource::COLORS)]
        public string $color,

        #[Assert\Count(min: 1, max: AddHighlightCommand::MAX_LINES)]
        public array $lines,

        #[Assert\Length(max: SetBookmarkCommand::MAX_NOTE_LENGTH)]
        public ?string $note = null,
    ) {
    }

    #[Assert\Callback]
    public function validateLines(ExecutionContextInterface $context): void
    {
        foreach ($this->lines as $index => $line) {
            if (!self::isBox($line)) {
                $context->buildViolation('A line is its left, top, right and bottom edge, as whole numbers from 0 to 10000.')
                    ->atPath('lines[' . $index . ']')
                    ->addViolation();
            }
        }
    }

    private static function isBox(mixed $line): bool
    {
        return is_array($line) && array_is_list($line) && count($line) === 4
            && array_all($line, static fn (mixed $edge): bool => is_int($edge) && $edge >= 0 && $edge <= 10000)
            && $line[0] < $line[2] && $line[1] < $line[3];
    }
}
