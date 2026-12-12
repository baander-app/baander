<?php

declare(strict_types=1);

namespace App\Party\Application\Exception;

use App\Shared\Application\Exception\NotFoundException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The media a member named does not exist, or the member cannot see it in their own libraries.
 *
 * One exception covers both cases, with the body an unknown resource gets, so a response cannot
 * reveal that media outside the member's libraries exists.
 */
final class PartyMediaNotFoundException extends NotFoundException implements TranslatableInterface
{
    public function __construct()
    {
        parent::__construct('Resource not found.');
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.not_found.resource', [], 'messages', $locale);
    }
}
