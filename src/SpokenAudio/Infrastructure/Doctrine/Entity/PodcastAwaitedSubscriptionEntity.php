<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A podcast of a list that a member brought, until the server has subscribed to it, and afterwards when it could not.
 * Written by AwaitedSubscriptionStore. The foreign keys are declared by SpokenAudioForeignKeys.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'podcast_awaited_subscriptions')]
#[ORM\UniqueConstraint(name: 'uniq_podcast_awaited_subscriptions_user_library_digest', columns: ['user_id', 'library_id', 'address_digest'])]
#[ORM\Index(name: 'idx_podcast_awaited_subscriptions_library_id', columns: ['library_id'])]
#[ORM\Index(name: 'idx_podcast_awaited_subscriptions_next_try_at', columns: ['next_try_at'])]
class PodcastAwaitedSubscriptionEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $id,

        #[ORM\Column(type: 'uuid')]
        private Uuid $userId,

        #[ORM\Column(type: 'uuid')]
        private Uuid $libraryId,

        #[ORM\Column(type: 'text')]
        private string $name,

        /** It can hold the key of a subscriber. Null for one that the server does not ask. */
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $address,

        #[ORM\Column(type: 'text')]
        private string $addressDigest,

        #[ORM\Column(type: 'text')]
        private string $state,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $reason,

        #[ORM\Column(type: 'integer', options: ['default' => 0])]
        private int $tries,

        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $nextTryAt,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $createdAt,
    ) {}
}
