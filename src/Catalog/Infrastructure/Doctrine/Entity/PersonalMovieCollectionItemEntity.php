<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'personal_movie_collection_items')]
#[ORM\Index(name: 'idx_personal_movie_collection_items_collection_id_position', columns: ['collection_id', 'position'])]
#[ORM\Index(name: 'idx_personal_movie_collection_items_movie_id', columns: ['movie_id'])]
class PersonalMovieCollectionItemEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    public Uuid $collectionId;
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    public Uuid $movieId;
    #[ORM\Column(type: 'integer')]
    public int $position;
}
