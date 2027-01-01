<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The one key pair that the server made itself. Written by StoredPushServerKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'push_server_keys')]
class PushServerKeysEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'smallint')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private int $id,

        #[ORM\Column(type: 'text')]
        private string $publicKey,

        #[ORM\Column(type: 'text')]
        private string $sealedPrivateKey,

        #[ORM\Column(type: 'datetime_immutable')]
        private \DateTimeImmutable $createdAt,
    ) {}
}
