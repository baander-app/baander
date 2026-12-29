<?php

declare(strict_types=1);

namespace App\Reading\Application\Exception;

use App\Shared\Application\Exception\ServiceUnavailableException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The page waits behind others that are drawn, and stays in the queue. */
final class IssuePageNotReadyException extends ServiceUnavailableException implements TranslatableInterface
{
    public const int RETRY_AFTER_SECONDS = 2;

    public function __construct()
    {
        parent::__construct('The page is not ready yet. Try again shortly.', ['reason' => 'page_not_ready']);
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.page_not_ready', [], 'reading', $locale);
    }
}
