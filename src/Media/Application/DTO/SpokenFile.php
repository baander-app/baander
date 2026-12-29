<?php

declare(strict_types=1);

namespace App\Media\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** One file of a book, or the file of an episode, with what its delivery depends on. */
#[Exclude]
final readonly class SpokenFile
{
    /**
     * @param PublicId $item            the book or the episode
     * @param string   $path            where the import found the file; a delivery resolves it inside the library again
     * @param int      $lengthMs        the length of its audio
     * @param ?string  $containerFormat the demuxer that the probe named; without one the file's extension decides
     * @param ?string  $sourceHash      the xxh3 of its content, which a copy of the audio is made against
     */
    public function __construct(
        public PublicId $publicId,
        public PublicId $item,
        public Uuid $libraryId,
        public string $path,
        public int $lengthMs,
        public ?string $codec,
        public ?int $streamIndex,
        public ?int $channels,
        public ?string $containerFormat = null,
        public ?string $sourceHash = null,
    ) {}
}
