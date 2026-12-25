<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller\Subsonic;

use App\Catalog\Application\Dto\SubsonicMember;
use App\Catalog\Application\Service\SubsonicPlayQueueService;
use App\Shared\Application\Exception\InvalidInputException;

/** The protocol's play queue methods, which name the current song by its ID or, in the extension, by its place. */
final readonly class SubsonicPlayQueueMethods
{
    public function __construct(private SubsonicPlayQueueService $queue)
    {
    }

    /** @return array<string, mixed> */
    public function getPlayQueue(SubsonicMember $member): array
    {
        return ['playQueue' => $this->queue->bySong($member)];
    }

    /** @return array<string, mixed> */
    public function getPlayQueueByIndex(SubsonicMember $member): array
    {
        return ['playQueueByIndex' => $this->queue->byIndex($member)];
    }

    /** @return array{} */
    public function savePlayQueue(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $songs = $parameters->all('id');
        $current = $parameters->optional('current');
        // The protocol requires the current song, but clients leave it out when nothing plays.
        $place = $current === null || $songs === [] ? 0 : array_search($current, $songs, true);
        if ($place === false) {
            throw new InvalidInputException('Parameter must be one of the queue\'s songs: current');
        }

        return $this->save($songs, $place, $parameters, $member);
    }

    /** @return array{} */
    public function savePlayQueueByIndex(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $songs = $parameters->all('id');
        $place = $parameters->optionalInteger('currentIndex');
        if ($place === null ? $songs !== [] : !isset($songs[$place])) {
            throw new InvalidInputException('Parameter must be the place of one of the queue\'s songs: currentIndex');
        }

        return $this->save($songs, $place ?? 0, $parameters, $member);
    }

    /**
     * @param list<string> $songs
     *
     * @return array{}
     */
    private function save(array $songs, int $current, SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $this->queue->save($songs, $current, $parameters->integer('position', 0), $parameters->optional('c') ?? '', $member);

        return [];
    }
}
