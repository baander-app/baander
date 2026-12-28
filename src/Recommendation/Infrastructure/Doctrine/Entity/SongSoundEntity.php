<?php

declare(strict_types=1);

namespace App\Recommendation\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * How a song sounds. It lives beside the song rather than in it, so that measuring a library tells no
 * client that its songs changed. The row is deleted with its song (fk_song_sounds_song_id).
 *
 * Read-only for the unit of work: SongSoundStore writes the rows with single statements, and the
 * mapping only declares the table to the schema tooling.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'song_sounds')]
#[ORM\Index(name: 'idx_song_sounds_measured_at', columns: ['measured_at'])]
class SongSoundEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    public Uuid $songId;

    /** The version of the measure. */
    #[ORM\Column(type: 'smallint')]
    public int $version;

    /** The hash of the file that was measured; the song's own is another one once the file changed. */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $fileHash;

    /** @var list<float>|null null when the file held no audio that can be measured */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    public ?array $sound;

    #[ORM\Column(type: 'datetime_immutable')]
    public DateTimeImmutable $measuredAt;

    /** When a measurement that failed for a reason outside the file is tried again. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?DateTimeImmutable $retryAt;
}
