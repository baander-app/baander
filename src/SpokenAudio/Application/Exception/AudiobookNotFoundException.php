<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Exception;

use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AudiobookNotFoundException extends NotFoundException implements TranslatableInterface
{
    private function __construct(private readonly string $kind, private readonly PublicId $id, string $message)
    {
        parent::__construct(sprintf($message, $id->toString()));
    }

    public static function book(PublicId $id): self
    {
        return new self('book', $id, 'Audiobook "%s" not found.');
    }

    public static function file(PublicId $id): self
    {
        return new self('file', $id, 'The audiobook has no file "%s".');
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.not_found.' . $this->kind, ['id' => $this->id->toString()], 'spoken_audio', $locale);
    }
}
