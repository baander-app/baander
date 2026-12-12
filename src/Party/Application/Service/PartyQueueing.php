<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\Command\PartyInput;
use App\Party\Application\DTO\PartyMedia;
use App\Party\Application\DTO\PartyMediaReference;
use App\Party\Application\Exception\PartyMediaNotFoundException;
use App\Party\Application\Port\PartyMediaPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\PartyItemSnapshot;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;

/**
 * Turns what a member names into queue items: the member must see the media in their own
 * libraries, and each item keeps what it shows, with the member's name, from the moment it
 * joins the queue.
 */
final readonly class PartyQueueing
{
    /** The most items a party's queue holds, played and skipped ones included. */
    public const int QUEUE_LIMIT = PartyTimeline::QUEUE_LIMIT;

    public function __construct(
        private PartyMediaPortInterface $media,
        private PartyPublicIdentityPortInterface $identities,
    ) {
    }

    /**
     * @return non-empty-list<PartyMedia>
     *
     * @throws InvalidInputException       when the party's kind does not play the media
     * @throws PartyMediaNotFoundException when the media does not exist or the member cannot see it
     */
    public function resolve(Uuid $userId, PartyKind $kind, PartyMediaReference $reference): array
    {
        return $this->media->resolve($userId, PartyInput::requireKind($kind, $reference));
    }

    /**
     * The media the member can see of what the references name, in their order; the rest is
     * left out.
     *
     * @param list<PartyMediaReference> $references
     *
     * @return list<PartyMedia>
     */
    public function resolveVisible(Uuid $userId, PartyKind $kind, array $references): array
    {
        $media = [];
        foreach ($references as $reference) {
            try {
                $media = [...$media, ...$this->resolve($userId, $kind, $reference)];
            } catch (PartyMediaNotFoundException) {
                continue;
            }
        }

        return $media;
    }

    /** @return list<PartyMedia> */
    public function followingEpisodes(Uuid $userId, PartyMedia $episode, int $limit): array
    {
        return $limit > 0 ? $this->media->followingEpisodes($userId, $episode, $limit) : [];
    }

    /**
     * Queue items for the media the member added to the party, from the position on.
     *
     * @param list<PartyMedia> $media
     *
     * @return list<PartyItem>
     */
    public function items(SyncedPartySession $session, Uuid $userId, array $media, int $position): array
    {
        $name = $this->identities->userName($userId);

        return array_map(
            static fn (PartyMedia $media, int $offset): PartyItem => PartyItem::queue(
                $session,
                $media->kind,
                $media->mediaId,
                $userId,
                $position + $offset,
                new PartyItemSnapshot($media->title, $media->subtitle, $media->artwork, $name),
            ),
            $media,
            array_keys($media),
        );
    }
}
