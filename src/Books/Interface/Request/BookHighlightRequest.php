<?php

declare(strict_types=1);

namespace App\Books\Interface\Request;

use App\Books\Interface\Resource\BookMarkResource;
use App\Shared\Domain\Service\MarkText;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'The server takes the words of the passage from the book.',
    type: 'object',
    properties: [
        'section' => new OA\Schema(type: 'integer', minimum: 1, description: 'The number of the section'),
        'start' => new OA\Schema(type: 'integer', minimum: 0, description: 'The first character of the passage, counted from 0 in the section'),
        'end' => new OA\Schema(type: 'integer', minimum: 1, description: 'The character behind the last one, at most ' . MarkText::MAX_PASSAGE_LENGTH . ' characters behind the first'),
        'color' => new OA\Schema(type: 'string', enum: BookMarkResource::COLORS),
        'note' => new OA\Schema(type: 'string', nullable: true, maxLength: MarkText::MAX_NOTE_LENGTH),
        'revision' => new OA\Schema(type: 'string', nullable: true, maxLength: 64, description: 'The `revision` of the book as the client loaded it. When the text has changed since, the answer is 409 with the reason `book_changed`, and the book has to be loaded again'),
    ],
    required: ['section', 'start', 'end', 'color'],
    component: 'BookHighlightRequest',
)]
final readonly class BookHighlightRequest
{
    public function __construct(
        #[Assert\Positive]
        public int $section,
        #[Assert\PositiveOrZero]
        public int $start,
        #[Assert\GreaterThan(propertyPath: 'start')]
        public int $end,
        #[Assert\Choice(choices: BookMarkResource::COLORS)]
        public string $color,
        #[Assert\Length(max: MarkText::MAX_NOTE_LENGTH)]
        public ?string $note = null,

        #[Assert\Length(max: 64)]
        public ?string $revision = null,
    ) {
    }
}
