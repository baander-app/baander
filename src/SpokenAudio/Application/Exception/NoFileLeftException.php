<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Exception;

use App\Shared\Application\Exception\ConflictException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Splitting off every file would leave a book without one. */
final class NoFileLeftException extends ConflictException implements TranslatableInterface
{
    public function __construct()
    {
        parent::__construct('At least one file has to stay in the book.', ['reason' => 'no_file_left']);
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.no_file_left', [], 'spoken_audio', $locale);
    }
}
