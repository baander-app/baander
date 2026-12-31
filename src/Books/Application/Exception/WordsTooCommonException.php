<?php

declare(strict_types=1);

namespace App\Books\Application\Exception;

use App\Shared\Application\Exception\InvalidInputException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The words stand in so many passages that the server does not count them for each book. */
final class WordsTooCommonException extends InvalidInputException implements TranslatableInterface
{
    public const string REASON = 'words_too_common';

    public function __construct()
    {
        parent::__construct('These words stand in too many places. Add a rarer one.', ['reason' => self::REASON]);
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.words_too_common', [], 'books', $locale);
    }
}
