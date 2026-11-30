<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'personal_movie_collections')]
#[ORM\UniqueConstraint(name: 'uniq_personal_movie_collections_public_id', columns: ['public_id'])]
#[ORM\Index(name: 'idx_personal_movie_collections_user_id', columns: ['user_id'])]
class PersonalMovieCollectionEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    public Uuid $id;
    #[ORM\Column(type: 'public_id')]
    public PublicId $publicId;
    #[ORM\Column(name: 'user_id', type: 'uuid')]
    public Uuid $ownerId;
    #[ORM\Column(type: 'text')]
    public string $name;
    #[ORM\Column(type: 'integer')]
    public int $revision;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $createdAt;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $updatedAt;
}
