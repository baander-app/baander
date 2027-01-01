<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Service\FeedSchedule;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use DateTimeImmutable;

/** The feed of a show that Bånder follows, and how reading it goes. */
final class PodcastFeed
{
    private const int FILING_MINUTES = 2;

    private function __construct(private PodcastFeedState $state) {}

    /** @param ?Uuid $addedBy the member who subscribed */
    public static function create(Uuid $showId, Uuid $libraryId, FeedAddress $address, ?Uuid $addedBy, DateTimeImmutable $now): self
    {
        return new self(new PodcastFeedState($showId, $libraryId, $address, $addedBy, createdAt: $now, nextReadAt: $now));
    }

    public static function reconstitute(PodcastFeedState $state): self
    {
        return new self($state);
    }

    /**
     * All of it was read and filed.
     *
     * @param ?string            $etag   with `modified` what spares the next reading when nothing changed
     * @param ?DateTimeImmutable $newest when the newest episode came out
     */
    public function wasRead(DateTimeImmutable $now, ?string $etag, ?string $modified, ?DateTimeImmutable $newest): void
    {
        $this->state->etag = $etag;
        $this->state->modified = $modified;
        $this->hasAnswered($now, $newest);
    }

    /** It is being filed, for which no other reading has to begin. One that nobody finishes begins again after a while. */
    public function isBeingFiled(DateTimeImmutable $now): void
    {
        $this->state->nextReadAt = $now->modify('+' . self::FILING_MINUTES . ' minutes');
    }

    /** Nobody files it any more, and the next reading can begin. */
    public function isLeftToTheNextReading(DateTimeImmutable $now): void
    {
        $this->state->nextReadAt = $now;
    }

    /** The show has the picture at this address now. */
    public function showsPicture(#[\SensitiveParameter] string $address): void
    {
        $this->state->picture = $address;
    }

    /** It answered that nothing changed. */
    public function hasAnswered(DateTimeImmutable $now, ?DateTimeImmutable $newest): void
    {
        $this->state->readAt = $now;
        $this->state->nextReadAt = FeedSchedule::afterReading($now, $newest, $this->state->showId->toString());
        $this->state->failures = 0;
        $this->state->failingSince = null;
        $this->state->failure = null;
    }

    public function hasFailed(DateTimeImmutable $now, FeedRefusal $reason): void
    {
        ++$this->state->failures;
        $this->state->failingSince ??= $now;
        $this->state->failure = $reason;
        $isOver = $reason === FeedRefusal::Gone
            || ($reason === FeedRefusal::NotFound && $this->state->failingSince <= $now->modify('-' . FeedSchedule::NOT_FOUND_DAYS . ' days'));
        $this->state->nextReadAt = $isOver ? null : FeedSchedule::afterFailure($now, $this->state->failures, $this->state->showId->toString());
    }

    /** The publisher moved it. What spared a reading belongs to the former address. */
    public function moveTo(FeedAddress $address): void
    {
        $this->state->address = $address;
        $this->state->etag = null;
        $this->state->modified = null;
    }

    public function isDue(DateTimeImmutable $now): bool
    {
        return $this->state->nextReadAt !== null && $this->state->nextReadAt <= $now;
    }

    public function getShowId(): Uuid
    {
        return $this->state->showId;
    }

    public function getLibraryId(): Uuid
    {
        return $this->state->libraryId;
    }

    public function getAddress(): FeedAddress
    {
        return $this->state->address;
    }

    public function getState(): PodcastFeedState
    {
        return $this->state;
    }
}
