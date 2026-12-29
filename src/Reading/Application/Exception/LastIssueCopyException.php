<?php

declare(strict_types=1);

namespace App\Reading\Application\Exception;

use App\Shared\Application\Exception\ConflictException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Separating the only copy of an issue would leave an issue without a file. */
final class LastIssueCopyException extends ConflictException implements TranslatableInterface
{
    public function __construct()
    {
        parent::__construct('The issue has no other copy, so this one cannot be separated.', ['reason' => 'last_copy']);
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.last_copy', [], 'reading', $locale);
    }
}
