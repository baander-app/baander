<?php

declare(strict_types=1);

namespace App\Books\Interface\Request;

use App\Books\Interface\Resource\BookMarkResource;
use App\Shared\Domain\Service\MarkText;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'What is left out stays as it is.',
    type: 'object',
    properties: [
        'note' => new OA\Schema(type: 'string', nullable: true, maxLength: MarkText::MAX_NOTE_LENGTH, description: 'An empty one or null removes the note'),
        'color' => new OA\Schema(type: 'string', enum: BookMarkResource::COLORS, description: 'For a highlight only'),
    ],
    component: 'ChangeBookMarkRequest',
)]
final readonly class ChangeBookMarkRequest
{
    public function __construct(
        #[Assert\Length(max: MarkText::MAX_NOTE_LENGTH)]
        public ?string $note = null,

        #[Assert\Choice(choices: BookMarkResource::COLORS)]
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
