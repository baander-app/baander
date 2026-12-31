<?php

declare(strict_types=1);

namespace App\Books\Application\Exception;

use App\Shared\Application\Exception\InvalidInputException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class InvalidBookCorrectionException extends InvalidInputException implements TranslatableInterface
{
    private const array MESSAGES = [
        'nothing' => 'Give at least one field to correct.',
        'title' => 'A title cannot be empty.',
        'text' => 'A name needs a visible character and cannot hold a control character.',
        'length' => 'A text is longer than 500 characters.',
        'number' => 'A number needs a series.',
        'other_library' => 'A book stays in its library, and the chosen one belongs to another.',
        'same_book' => 'A book cannot be joined with itself.',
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
        return $translator->trans('errors.invalid.' . $this->reason, [], 'books', $locale);
    }
}
