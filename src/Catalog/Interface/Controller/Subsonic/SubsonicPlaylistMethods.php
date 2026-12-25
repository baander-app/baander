<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller\Subsonic;

use App\Catalog\Application\Dto\SubsonicMember;
use App\Catalog\Application\Service\SubsonicPlaylistService;

/** The protocol's playlist methods: their parameters and the content of their answers. */
final readonly class SubsonicPlaylistMethods
{
    public function __construct(private SubsonicPlaylistService $playlists)
    {
    }

    /** @return array<string, mixed> */
    public function getPlaylists(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $parameters->assertOwnUsername($member->username);

        return ['playlists' => ['playlist' => $this->playlists->all($member)]];
    }

    /** @return array<string, mixed> */
    public function getPlaylist(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        return ['playlist' => $this->playlists->playlist($parameters->id(), $member) ?? throw SubsonicError::notFound()];
    }

    /** @return array<string, mixed> */
    public function createPlaylist(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $songs = $parameters->all('songId');
        if ($parameters->optional('playlistId') === null) {
            $playlist = $this->playlists->create($parameters->required('name'), $songs, $member);
        } else {
            $playlist = $parameters->id('playlistId');
            $this->playlists->replaceSongs($playlist, $songs, $member);
        }

        return ['playlist' => $this->playlists->playlist($playlist, $member) ?? throw SubsonicError::notFound()];
    }

    /** @return array{} */
    public function updatePlaylist(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $this->playlists->change(
            $parameters->id('playlistId'),
            $parameters->optional('name'),
            // Clients send an empty comment to remove it.
            $parameters->text('comment'),
            $parameters->boolean('public'),
            $parameters->places('songIndexToRemove'),
            $parameters->all('songIdToAdd'),
            $member,
        );

        return [];
    }

    /** @return array{} */
    public function deletePlaylist(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $this->playlists->delete($parameters->id(), $member);

        return [];
    }
}
