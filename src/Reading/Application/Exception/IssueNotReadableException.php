<?php

declare(strict_types=1);

namespace App\Reading\Application\Exception;

use App\Reading\Domain\ValueObject\CopyCondition;
use App\Shared\Application\Exception\ConflictException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** None of the issue's files has pages; the reason names what the import found in the best one. */
final class IssueNotReadableException extends ConflictException implements TranslatableInterface
{
    public function __construct(CopyCondition $condition)
    {
        parent::__construct('The pages of this issue cannot be read.', ['reason' => $condition->value]);
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.not_readable', [], 'reading', $locale);
    }
}
