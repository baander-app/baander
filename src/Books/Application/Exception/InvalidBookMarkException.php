<?php

declare(strict_types=1);

namespace App\Books\Application\Exception;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Service\MarkText;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class InvalidBookMarkException extends InvalidInputException implements TranslatableInterface
{
    private const array MESSAGES = [
        'bookmark_has_no_color' => 'Only a highlight has a color.',
        'passage_without_text' => 'The passage holds nothing to read.',
        'passage_too_long' => 'A highlight has at most ' . MarkText::MAX_PASSAGE_LENGTH . ' characters.',
    ];

    /** @param key-of<self::MESSAGES> $reason */
    private function __construct(private readonly string $reason)
    {
        parent::__construct(self::MESSAGES[$reason]);
    }

    /** @param key-of<self::MESSAGES> $reason */
    public static function because(string $reason): self
    {
        return new self($reason);
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.' . $this->reason, ['count' => MarkText::MAX_PASSAGE_LENGTH], 'books', $locale);
    }
}
