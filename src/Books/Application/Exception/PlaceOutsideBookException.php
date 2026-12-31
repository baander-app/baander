<?php

declare(strict_types=1);

namespace App\Books\Application\Exception;

use App\Shared\Application\Exception\InvalidInputException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The section does not exist, or is shorter. */
final class PlaceOutsideBookException extends InvalidInputException implements TranslatableInterface
{
    public function __construct(private readonly int $section, private readonly int $character)
    {
        parent::__construct(sprintf('The book has no character %d in section %d.', $character, $section));
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        // As text, because the catalogs would group the digits of a number.
        return $translator->trans('errors.no_such_place', ['section' => (string) $this->section, 'character' => (string) $this->character], 'books', $locale);
    }
}
