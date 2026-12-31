<?php

declare(strict_types=1);

namespace App\Books\Application\Exception;

use App\Shared\Application\Exception\ConflictException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Separating the only file of a book would leave a book without one. */
final class LastBookFileException extends ConflictException implements TranslatableInterface
{
    public function __construct()
    {
        parent::__construct('The book has no other file, so this one cannot be separated.', ['reason' => 'last_file']);
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.last_file', [], 'books', $locale);
    }
}
