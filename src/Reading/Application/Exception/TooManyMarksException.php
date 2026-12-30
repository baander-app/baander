<?php

declare(strict_types=1);

namespace App\Reading\Application\Exception;

use App\Shared\Application\Exception\ConflictException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The member has as many marks in the issue as one can have. */
final class TooManyMarksException extends ConflictException implements TranslatableInterface
{
    public function __construct()
    {
        parent::__construct('This issue has as many bookmarks as it can hold. Remove one to add another.', ['reason' => 'too_many_marks']);
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.too_many_marks', [], 'reading', $locale);
    }
}
