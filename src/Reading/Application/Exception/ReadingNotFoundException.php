<?php

declare(strict_types=1);

namespace App\Reading\Application\Exception;

use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The publication, issue, copy or mark does not exist, or lies in a library that the member cannot open. */
final class ReadingNotFoundException extends NotFoundException implements TranslatableInterface
{
    private function __construct(private readonly string $kind, private readonly PublicId $id, string $message)
    {
        parent::__construct(sprintf($message, $id->toString()));
    }

    public static function publication(PublicId $id): self
    {
        return new self('publication', $id, 'Publication "%s" not found.');
    }

    public static function issue(PublicId $id): self
    {
        return new self('issue', $id, 'Issue "%s" not found.');
    }

    public static function copy(PublicId $id): self
    {
        return new self('copy', $id, 'The issue has no copy "%s".');
    }

    public static function mark(PublicId $id): self
    {
        return new self('mark', $id, 'The mark "%s" was not found.');
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.not_found.' . $this->kind, ['id' => $this->id->toString()], 'reading', $locale);
    }
}
