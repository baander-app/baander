<?php

declare(strict_types=1);

namespace App\Reading\Application\Exception;

use App\Shared\Application\Exception\InvalidInputException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

final class InvalidIssueCorrectionException extends InvalidInputException implements TranslatableInterface
{
    private const array MESSAGES = [
        'date' => 'The date must be a day such as 2026-12-17 or a month such as 2026-12.',
        'week' => 'The year of the issue does not have this week.',
        'number' => 'The issue number is out of range.',
        'year' => 'The year must have four digits.',
        'name' => 'The name of an issue cannot be empty or hold a control character.',
        'title' => 'A title cannot be empty or hold a control character.',
        'language' => 'Give a language as its code of two letters, such as "da", or nothing to let the server find it.',
        'nothing' => 'Give a title, a direction or a language.',
        'two_titles' => 'Give either an existing title or a new one.',
        'other_library' => 'An issue stays in its library, and the chosen title or issue belongs to another one.',
        'same_issue' => 'An issue cannot be joined with itself.',
        'other_kind' => 'A comic and a magazine cannot be one issue.',
    ];

    /** @param key-of<self::MESSAGES> $reason */
    private function __construct(private readonly string $reason, ?Throwable $previous)
    {
        parent::__construct(self::MESSAGES[$reason], previous: $previous);
    }

    /** @param key-of<self::MESSAGES> $reason */
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self($reason, $previous);
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.invalid.' . $this->reason, [], 'reading', $locale);
    }
}
