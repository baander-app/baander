<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Exception;

use App\Shared\Application\Exception\InvalidInputException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class InvalidCorrectionException extends InvalidInputException implements TranslatableInterface
{
    private const array MESSAGES = [
        'nothing' => 'Give at least one field to correct.',
        'title' => 'A title cannot be empty.',
        'length' => 'A description has at most 20,000 characters, and every other text at most 500.',
        'year' => 'The year must have four digits.',
        'place' => 'A place needs a series.',
        'same_book' => 'A book cannot be joined with itself.',
        'other_library' => 'A book stays in its library, and the other book belongs to another one.',
        'date' => 'The date must be a day, such as 2026-03-01.',
        'number' => 'A season and a number count from 0 to 99,999.',
        'no_files' => 'Choose the files that become a book of their own.',
        'cover' => 'The cover must be a JPEG, PNG or WebP image of at most 10 MB.',
    ];

    /** @param key-of<self::MESSAGES> $reason */
    private function __construct(private readonly string $reason)
    {
        parent::__construct(self::MESSAGES[$reason]);
    }

    /** @param key-of<self::MESSAGES> $reason */
    public static function because(string $reason): self
    {
        return new self($reason);
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.invalid.' . $this->reason, [], 'spoken_audio', $locale);
    }
}
