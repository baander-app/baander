<?php

declare(strict_types=1);

namespace App\Books\Application\Exception;

use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The book, file or mark does not exist, or lies in a library that the member cannot open. */
final class BooksNotFoundException extends NotFoundException implements TranslatableInterface
{
    private function __construct(private readonly string $kind, private readonly PublicId $id, string $message)
    {
        parent::__construct(sprintf($message, $id->toString()));
    }

    public static function book(PublicId $id): self
    {
        return new self('book', $id, 'Book "%s" not found.');
    }

    public static function file(PublicId $id): self
    {
        return new self('file', $id, 'The book has no file "%s".');
    }

    public static function mark(PublicId $id): self
    {
        return new self('mark', $id, 'The mark "%s" was not found.');
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.not_found.' . $this->kind, ['id' => $this->id->toString()], 'books', $locale);
    }
}
