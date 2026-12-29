<?php

declare(strict_types=1);

namespace App\Media\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A book or a podcast episode as a player needs it: one length and one list of chapters over all its files. */
#[Exclude]
final readonly class SpokenItem
{
    /**
     * @param ?string             $byline   who to name below the title: a book's authors, or an episode's show
     * @param ?PublicId           $cover    the stored picture
     * @param list<SpokenFile>    $files    in playing order
     * @param list<SpokenChapter> $chapters in the order of time
     */
    public function __construct(
        public PublicId $publicId,
        public Uuid $libraryId,
        public string $title,
        public ?string $byline,
        public ?PublicId $cover,
        public array $files,
        public array $chapters,
    ) {}
}
