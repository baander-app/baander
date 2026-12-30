<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use App\Reading\Application\Command\SetBookmarkCommand;
use App\Reading\Interface\Resource\PageMarkResource;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'What is left out stays as it is.',
    type: 'object',
    properties: [
        'note' => new OA\Schema(type: 'string', nullable: true, maxLength: SetBookmarkCommand::MAX_NOTE_LENGTH, description: 'An empty one or null removes the note'),
        'color' => new OA\Schema(type: 'string', enum: PageMarkResource::COLORS, description: 'For a highlight only'),
    ],
    component: 'ChangeMarkRequest',
)]
final readonly class ChangeMarkRequest
{
    public function __construct(
        #[Assert\Length(max: SetBookmarkCommand::MAX_NOTE_LENGTH)]
        public ?string $note = null,

        #[Assert\Choice(choices: PageMarkResource::COLORS)]
        public ?string $color = null,
    ) {
    }

    /**
     * @param Request $request the one this was read from, which alone tells null from a note left out
     *
     * @return string|null null when the stored note stays as it is
     */
    public function newNote(Request $request): ?string
    {
        return $request->getPayload()->has('note') ? (string) $this->note : null;
    }
}
