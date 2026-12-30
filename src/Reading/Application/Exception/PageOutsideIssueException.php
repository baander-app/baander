<?php

declare(strict_types=1);

namespace App\Reading\Application\Exception;

use App\Shared\Application\Exception\InvalidInputException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PageOutsideIssueException extends InvalidInputException implements TranslatableInterface
{
    public function __construct(private readonly int $page)
    {
        parent::__construct(sprintf('The issue has no page %d.', $page));
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        // As text, because the catalogs would group the digits of a number.
        return $translator->trans('errors.no_such_page', ['page' => (string) $this->page], 'reading', $locale);
    }
}
