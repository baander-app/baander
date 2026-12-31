<?php

declare(strict_types=1);

namespace App\Books\Application\Exception;

use App\Shared\Application\Exception\ServiceUnavailableException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The book is being prepared, and stays in the queue. */
final class BookNotReadyException extends ServiceUnavailableException implements TranslatableInterface
{
    public const int RETRY_AFTER_SECONDS = 2;

    public const string REASON = 'book_not_ready';

    public function __construct()
    {
        parent::__construct('The book is being prepared. Try again shortly.', ['reason' => self::REASON]);
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.book_not_ready', [], 'books', $locale);
    }
}
