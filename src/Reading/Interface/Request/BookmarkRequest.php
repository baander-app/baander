<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use App\Reading\Application\Command\SetBookmarkCommand;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'note' => new OA\Schema(type: 'string', nullable: true, maxLength: SetBookmarkCommand::MAX_NOTE_LENGTH, description: 'Left out, a stored note stays as it is; an empty one or null removes it'),
    ],
    component: 'BookmarkRequest',
)]
final readonly class BookmarkRequest
{
    public function __construct(
        #[Assert\Length(max: SetBookmarkCommand::MAX_NOTE_LENGTH)]
        public ?string $note = null,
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
