<?php

declare(strict_types=1);

namespace App\Books\Interface\Request;

use App\Shared\Domain\Service\MarkText;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'note' => new OA\Schema(type: 'string', nullable: true, maxLength: MarkText::MAX_NOTE_LENGTH, description: 'Left out, a stored note stays as it is; an empty one or null removes it'),
        'revision' => new OA\Schema(type: 'string', nullable: true, maxLength: 64, description: 'The `revision` of the book as the client loaded it. When the text has changed since, the answer is 409 with the reason `book_changed`, and the book has to be loaded again'),
    ],
    component: 'BookBookmarkRequest',
)]
final readonly class BookBookmarkRequest
{
    public function __construct(
        #[Assert\Length(max: MarkText::MAX_NOTE_LENGTH)]
        public ?string $note = null,

        #[Assert\Length(max: 64)]
        public ?string $revision = null,
    ) {
    }

    /**
     * @param Request $request the one this was read from, which alone tells null from a note left out
     *
     * @return string|null null when a stored note stays as it is
     */
    public function newNote(Request $request): ?string
    {
        return $request->getPayload()->has('note') ? (string) $this->note : null;
    }
}
