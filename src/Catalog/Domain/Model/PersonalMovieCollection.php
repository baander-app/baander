<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

final class PersonalMovieCollection
{
    public const int NAME_LENGTH = 255;

    private function __construct(private PersonalMovieCollectionState $state)
    {
    }

    public static function create(Uuid $ownerId, string $name): self
    {
        return new self(new PersonalMovieCollectionState(new Uuid(), new PublicId(), $ownerId, self::name($name)));
    }

    public static function reconstitute(PersonalMovieCollectionState $state): self
    {
        return new self($state);
    }

    public function rename(string $name): void
    {
        $this->state->name = self::name($name);
        $this->changed();
    }

    public function add(PublicId $movie): void
    {
        if (in_array($movie->toString(), $this->state->movieIds, true)) {
            return;
        }
        $this->state->movieIds[] = $movie->toString();
        $this->changed();
    }

    public function remove(PublicId $movie): void
    {
        $ids = array_values(array_filter($this->state->movieIds, static fn (string $id): bool => $id !== $movie->toString()));
        if ($ids !== $this->state->movieIds) {
            $this->state->movieIds = $ids;
            $this->changed();
        }
    }

    /**
     * @param list<PublicId> $ordered
     * @param list<PublicId> $visible
     */
    public function reorder(array $ordered, array $visible): void
    {
        $order = array_map(static fn (PublicId $id): string => $id->toString(), $ordered);
        $visibleIds = array_map(static fn (PublicId $id): string => $id->toString(), $visible);
        $expected = $visibleIds;
        $actual = $order;
        sort($expected);
        sort($actual);
        if ($expected !== $actual || count(array_unique($order)) !== count($order)
            || array_diff($visibleIds, $this->state->movieIds) !== []) {
            throw new InvalidArgumentException('The order must contain each visible collection movie exactly once.');
        }
        $next = 0;
        foreach ($this->state->movieIds as &$id) {
            if (in_array($id, $visibleIds, true)) {
                $id = $order[$next++];
            }
        }
        unset($id);
        $this->changed();
    }

    public function getState(): PersonalMovieCollectionState
    {
        return $this->state;
    }

    public function id(): Uuid
    {
        return $this->state->id;
    }

    public function publicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function ownerId(): Uuid
    {
        return $this->state->ownerId;
    }

    public function getName(): string
    {
        return $this->state->name;
    }

    public function revision(): int
    {
        return $this->state->revision;
    }
    /** @return list<string> */
    public function movieIds(): array
    {
        return $this->state->movieIds;
    }

    private function changed(): void
    {
        ++$this->state->revision;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    private static function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_LENGTH) {
            throw new InvalidArgumentException('Collection name must contain between 1 and 255 characters.');
        }
        return $name;
    }
}
