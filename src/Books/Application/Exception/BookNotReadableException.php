<?php

declare(strict_types=1);

namespace App\Books\Application\Exception;

use App\Books\Domain\ValueObject\BookCondition;
use App\Shared\Application\Exception\ConflictException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** None of the book's files can be opened; the reason names what the import found in the best one. */
final class BookNotReadableException extends ConflictException implements TranslatableInterface
{
    public function __construct(private readonly BookCondition $condition)
    {
        parent::__construct(
            $condition === BookCondition::Protected ? 'This book is protected against copying and cannot be opened.' : 'This book cannot be opened.',
            ['reason' => $condition->value],
        );
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans($this->condition === BookCondition::Protected ? 'errors.protected' : 'errors.not_readable', [], 'books', $locale);
    }
}
