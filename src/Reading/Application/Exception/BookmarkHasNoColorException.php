<?php

declare(strict_types=1);

namespace App\Reading\Application\Exception;

use App\Shared\Application\Exception\InvalidInputException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class BookmarkHasNoColorException extends InvalidInputException implements TranslatableInterface
{
    public function __construct()
    {
        parent::__construct('Only a highlight has a color.');
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.bookmark_has_no_color', [], 'reading', $locale);
    }
}
