<?php

declare(strict_types=1);

namespace App\Books\Application\Exception;

use App\Shared\Application\Exception\ConflictException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The client counted a place in a text of the book that is no longer the one that members read. */
final class BookChangedException extends ConflictException implements TranslatableInterface
{
    public const string REASON = 'book_changed';

    public function __construct()
    {
        parent::__construct('The text of this book has changed. Open the book again.', ['reason' => self::REASON]);
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.book_changed', [], 'books', $locale);
    }
}
