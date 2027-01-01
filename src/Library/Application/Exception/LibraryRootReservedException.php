<?php

declare(strict_types=1);

namespace App\Library\Application\Exception;

use App\Shared\Application\Exception\ConflictException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The new library's root lies inside the folder in which the server keeps libraries itself, contains
 * it or is that folder; a scan of it would file their files a second time. HTTP answers 409 in the
 * request locale and console commands fail.
 */
final class LibraryRootReservedException extends ConflictException implements TranslatableInterface
{
    private function __construct(private readonly string $path, private readonly string $root)
    {
        parent::__construct(
            sprintf('The path "%s" lies inside or contains the folder "%s", in which Bånder keeps podcasts itself.', $path, $root),
            ['reason' => 'root_reserved'],
        );
    }

    public static function with(string $path, string $root): self
    {
        return new self($path, $root);
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.root_reserved', ['path' => $this->path, 'root' => $this->root], 'library', $locale);
    }
}
