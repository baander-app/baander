<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\DTO\EpisodeToFetch;
use App\SpokenAudio\Application\DTO\KeptEpisode;
use App\SpokenAudio\Application\Query\EpisodeFile;
use App\SpokenAudio\Domain\ValueObject\FileFailure;
use DateTimeImmutable;

/** The files of episodes that were asked for, those that are on their way, and those that the server keeps. */
interface EpisodeQueueInterface
{
    /** @return ?EpisodeFile null for an episode that the member cannot open */
    public function fileOf(PublicId $episode, LibraryReadScope $scope): ?EpisodeFile;

    /** A member asks. What failed before gets a new beginning, and what is on its way comes before those that nobody waits for. */
    public function ask(PublicId $episode, DateTimeImmutable $now): void;

    /**
     * Begins a turn: of those that a member asked for, and then of the others, with the one whose last turn is longest ago.
     *
     * @return ?EpisodeToFetch null when no file is asked for
     */
    public function begin(DateTimeImmutable $now): ?EpisodeToFetch;

    /** @param int $bytes what the server holds of it by now */
    public function progress(EpisodeToFetch $turn, int $bytes): void;

    /**
     * Ends a turn before the file is complete.
     *
     * @param array{url: string, etag: ?string, modified: ?string, total: ?int} $part
     * @param bool                                                              $isUndivided whether its publisher turned out to send no parts
     * @param bool                                                              $isInVain    whether it brought too little; after several such turns the file has failed
     */
    public function pause(EpisodeToFetch $turn, #[\SensitiveParameter] array $part, int $bytes, bool $isUndivided, bool $isInVain): void;

    /** Ends a turn without a file. After several of them, or for good, the file has failed. */
    public function fail(EpisodeToFetch $turn, FileFailure $reason, bool $isForGood): void;

    /** Ends a turn because the file is larger than its feed says. The next one makes room for the new size. */
    public function resize(EpisodeToFetch $turn, int $size): void;

    /** Asks again for the files for which there was no room, and for three days each hour for those that did not come for a passing reason. */
    public function askAgain(DateTimeImmutable $now): void;

    public function isWaiting(): bool;

    /** @return list<Uuid> the libraries whose files the server keeps */
    public function libraries(): array;

    /**
     * @param list<string> $episodes public IDs
     *
     * @return list<string> those of them that have no file, and for which none is on its way
     */
    public function withoutFile(array $episodes): array;

    /**
     * Marks the file as kept, inside the transaction that files it.
     *
     * @return bool false when the feed has another address for it by now, or nobody asks for it any more
     */
    public function keep(EpisodeToFetch $turn, DateTimeImmutable $now): bool;

    /** The bytes of all files and parts that the server holds. */
    public function bytesHeld(): int;

    /** The bytes of all files that can make room. */
    public function bytesThatMayGo(DateTimeImmutable $now): int;

    /** @return ?KeptEpisode null for an episode from a folder, and for one without a file */
    public function findKept(PublicId $episode): ?KeptEpisode;

    /** @return ?KeptEpisode the file that can go first: nobody has heard it for the longest time */
    public function firstToGo(DateTimeImmutable $now): ?KeptEpisode;

    /**
     * The server holds the file no more, inside the transaction that removes it. The episode stays with everybody's places.
     *
     * @return ?string its path; null when it is not kept any more
     */
    public function release(Uuid $episode, DateTimeImmutable $now): ?string;
}
