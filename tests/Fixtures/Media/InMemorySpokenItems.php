<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Media;

use App\Media\Application\DTO\SpokenChapter;
use App\Media\Application\DTO\SpokenFile;
use App\Media\Application\DTO\SpokenItem;
use App\Media\Application\Port\SpokenItemsInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

final class InMemorySpokenItems implements SpokenItemsInterface
{
    /** @var list<SpokenItem> */
    private array $items;

    public function __construct(SpokenItem ...$items)
    {
        $this->items = array_values($items);
    }

    /**
     * @param array<string, int> $files    the length in milliseconds by path
     * @param list<SpokenChapter> $chapters
     */
    public static function book(Uuid $library, array $files, array $chapters = [], string $codec = 'mp3', ?PublicId $cover = null): SpokenItem
    {
        $book = new PublicId();
        $list = [];
        foreach ($files as $path => $lengthMs) {
            $list[] = new SpokenFile(new PublicId(), $book, $library, $path, $lengthMs, $codec, 0, 1, sourceHash: is_file($path) ? hash_file('xxh3', $path) : str_repeat('a', 16));
        }

        return new SpokenItem($book, $library, 'The Lighthouse Keeper', 'Ellen Winther', $cover, $list, $chapters);
    }

    public function libraryOf(PublicId $item): ?Uuid
    {
        return $this->item($item)?->libraryId;
    }

    public function item(PublicId $item): ?SpokenItem
    {
        return array_find($this->items, static fn (SpokenItem $known): bool => $known->publicId->toString() === $item->toString());
    }

    public function isAwaited(PublicId $item): bool
    {
        return false;
    }

    public function file(PublicId $file): ?SpokenFile
    {
        foreach ($this->items as $item) {
            $found = array_find($item->files, static fn (SpokenFile $known): bool => $known->publicId->toString() === $file->toString());
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
