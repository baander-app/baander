<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command\MovieArtwork;

use App\Shared\Application\Exception\InvalidInputException;

/**
 * The two artwork slots a movie has. The value is also the route segment that names the slot.
 */
enum MovieArtworkKind: string
{
    case Poster = 'poster';
    case Backdrop = 'backdrop';

    public function label(): string
    {
        return match ($this) {
            self::Poster => 'Poster',
            self::Backdrop => 'Backdrop',
        };
    }

    public function field(): string
    {
        return match ($this) {
            self::Poster => 'posterUrl',
            self::Backdrop => 'backdropUrl',
        };
    }

    /**
     * @throws InvalidInputException when the name is neither poster nor backdrop
     */
    public static function fromInput(string $value): self
    {
        $normalized = trim($value) |> strtolower(...);

        return self::tryFrom($normalized)
            ?? throw new InvalidInputException(sprintf('Unknown artwork kind "%s". Allowed: poster, backdrop.', $value));
    }
}
