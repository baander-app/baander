<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller\Subsonic;

use App\Activity\Application\Exception\MemberGoneException;
use App\Auth\Application\DTO\SubsonicAccount;
use App\Auth\Application\Port\SubsonicAuthenticationInterface;
use App\Catalog\Application\Dto\SubsonicMember;
use App\Catalog\Application\Service\SubsonicCatalogService;
use App\Catalog\Application\Service\SubsonicDiscoveryService;
use App\Catalog\Application\Service\SubsonicPage;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Http\WritesByGet;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Subsonic-compatible REST API. It authenticates the protocol's query parameters itself on the
 * public firewall, resolves the account's library scope through the catalog ports, and serves
 * the same authorized media paths as the first-party API; no browser cookie or DPoP token is read.
 */
#[Route('/rest', name: 'subsonic_', defaults: [WritesByGet::ATTRIBUTE => true])]
final class SubsonicController
{
    /** The OpenSubsonic extensions this server has, with the versions of each. */
    private const array EXTENSIONS = [
        ['name' => 'apiKeyAuthentication', 'versions' => [1]],
        ['name' => 'formPost', 'versions' => [1]],
        ['name' => 'indexBasedQueue', 'versions' => [1]],
        ['name' => 'songLyrics', 'versions' => [1]],
        ['name' => 'topSongsByArtistId', 'versions' => [1]],
    ];

    private const int MAXIMUM_PAGE = 500;
    private const int MAXIMUM_CLIENT_NAME = 64;

    /** Stars and plays are stored one by one, unlike the songs of a playlist or a play queue. */
    private const int MAXIMUM_WRITES = 3_000;

    public function __construct(
        private readonly SubsonicAuthenticationInterface $authentication,
        private readonly SubsonicCatalogService $catalog,
        private readonly SubsonicDiscoveryService $discovery,
        private readonly SubsonicPlaylistMethods $playlists,
        private readonly SubsonicPlayQueueMethods $playQueue,
        private readonly PlaybackMediaAccessInterface $access,
        private readonly SubsonicStreamService $streams,
    ) {
    }

    #[Route('/{method}', name: 'rest', requirements: ['method' => '[A-Za-z0-9_.]+'], methods: ['GET', 'POST'])]
    public function handle(string $method, Request $request): Response
    {
        $format = 'xml';
        $method = preg_replace('/\.view$/i', '', $method) ?? $method;

        try {
            $parameters = SubsonicParameters::fromRequest($request);
            $format = in_array(strtolower($parameters->optional('f') ?? ''), ['json', 'jsonp'], true) ? 'json' : 'xml';
            $parameters->assertText();
            // The one method that a client may call before it knows how to sign in.
            $answer = strtolower($method) === 'getopensubsonicextensions'
                ? ['openSubsonicExtensions' => self::EXTENSIONS]
                : $this->answer($method, $parameters, $this->authenticate($parameters, $request->getClientIp()));
        } catch (InvalidInputException $error) {
            return SubsonicResponse::error(SubsonicError::MISSING_PARAMETER, $error->getMessage(), $format);
        } catch (SubsonicError $error) {
            return SubsonicResponse::error($error->getCode(), $error->getMessage(), $format);
        } catch (NotFoundException $error) {
            return SubsonicResponse::error(SubsonicError::NOT_FOUND, $error->getMessage(), $format);
        } catch (MemberGoneException $error) {
            return SubsonicResponse::error(SubsonicError::WRONG_CREDENTIALS, $error->getMessage(), $format);
        } catch (AccessDeniedException $error) {
            return SubsonicResponse::error(SubsonicError::NOT_AUTHORIZED, $error->getMessage(), $format);
        } catch (ConflictException $error) {
            return SubsonicResponse::error(SubsonicError::GENERIC, $error->getMessage(), $format);
        }

        return $answer instanceof Response ? $answer : SubsonicResponse::ok($answer, $format);
    }

    /** @return array<string, mixed>|Response the content of the envelope, or a file */
    private function answer(string $method, SubsonicParameters $parameters, SubsonicAccount $account): array|Response
    {
        $member = $this->catalog->member($account);

        return match (strtolower($method)) {
            'ping' => [],
            'getlicense' => ['license' => ['valid' => true]],
            'getmusicfolders' => ['musicFolders' => $this->catalog->folders()],
            'getindexes' => ['indexes' => $this->catalog->indexes($member)],
            'getartists' => ['artists' => $this->catalog->artists($member)],
            'getmusicdirectory' => ['directory' => $this->catalog->musicDirectory($parameters->id(), $member) ?? throw SubsonicError::notFound()],
            'getartist' => ['artist' => $this->catalog->artist($parameters->id(), $member) ?? throw SubsonicError::notFound()],
            'getalbum' => ['album' => $this->catalog->album($parameters->id(), $member) ?? throw SubsonicError::notFound()],
            'getsong' => ['song' => $this->catalog->song($parameters->id(), $member) ?? throw SubsonicError::notFound()],
            'getgenres' => ['genres' => ['genre' => $this->catalog->genres($member)]],
            'getalbumlist' => ['albumList' => ['album' => $this->albumList($parameters, $member, directories: true)]],
            'getalbumlist2' => ['albumList2' => ['album' => $this->albumList($parameters, $member)]],
            'getrandomsongs' => ['randomSongs' => ['song' => $this->randomSongs($parameters, $member)]],
            'getsongsbygenre' => ['songsByGenre' => ['song' => $this->songsByGenre($parameters, $member)]],
            'search2' => ['searchResult2' => $this->search($parameters, $member, directories: true)],
            'search3' => ['searchResult3' => $this->search($parameters, $member)],
            'getstarred' => ['starred' => $this->catalog->starred($member, directories: true)],
            'getstarred2' => ['starred2' => $this->catalog->starred($member)],
            'star' => $this->star(true, $parameters, $member),
            'unstar' => $this->star(false, $parameters, $member),
            'setrating' => $this->rate($parameters, $member),
            'scrobble' => $this->scrobble($parameters, $member),
            'getlyrics' => ['lyrics' => $this->catalog->lyrics($parameters->optional('artist') ?? '', $parameters->optional('title') ?? '', $member)],
            'getlyricsbysongid' => ['lyricsList' => [
                'structuredLyrics' => $this->catalog->structuredLyrics($parameters->id(), $member) ?? throw SubsonicError::notFound(),
            ]],
            'getalbuminfo', 'getalbuminfo2' => ['albumInfo' => $this->discovery->albumInfo($parameters->id(), $member) ?? throw SubsonicError::notFound()],
            'getartistinfo' => ['artistInfo' => $this->artistInfo($parameters, $member, directories: true)],
            'getartistinfo2' => ['artistInfo2' => $this->artistInfo($parameters, $member)],
            'gettopsongs' => ['topSongs' => ['song' => $this->topSongs($parameters, $member)]],
            'getsimilarsongs' => ['similarSongs' => ['song' => $this->similarSongs($parameters, $member)]],
            'getsimilarsongs2' => ['similarSongs2' => ['song' => $this->similarSongs($parameters, $member)]],
            'getcoverart' => $this->coverArt($parameters, $member),
            'stream' => $this->stream($parameters, $account, false),
            'download' => $this->stream($parameters, $account, true),
            'getplaylists' => $this->playlists->getPlaylists($parameters, $member),
            'getplaylist' => $this->playlists->getPlaylist($parameters, $member),
            'createplaylist' => $this->playlists->createPlaylist($parameters, $member),
            'updateplaylist' => $this->playlists->updatePlaylist($parameters, $member),
            'deleteplaylist' => $this->playlists->deletePlaylist($parameters, $member),
            'getplayqueue' => $this->playQueue->getPlayQueue($member),
            'getplayqueuebyindex' => $this->playQueue->getPlayQueueByIndex($member),
            'saveplayqueue' => $this->playQueue->savePlayQueue($parameters, $member),
            'saveplayqueuebyindex' => $this->playQueue->savePlayQueueByIndex($parameters, $member),
            'tokeninfo' => ['tokenInfo' => ['username' => $account->email]],
            'getuser' => ['user' => $this->user($parameters, $account)],
            'getscanstatus' => ['scanStatus' => $this->catalog->scanStatus($member)],
            default => throw new SubsonicError('Unknown method: ' . $method, SubsonicError::GENERIC),
        };
    }

    /** @return list<array<string, mixed>> */
    private function albumList(SubsonicParameters $parameters, SubsonicMember $member, bool $directories = false): array
    {
        return $this->catalog->albumList(
            $parameters->required('type'),
            $parameters->integer('size', 10, maximum: self::MAXIMUM_PAGE),
            $parameters->integer('offset', 0),
            $member,
            $parameters->optionalInteger('fromYear'),
            $parameters->optionalInteger('toYear'),
            $parameters->optional('genre'),
            $directories,
        );
    }

    /** @return list<array<string, mixed>> */
    private function randomSongs(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        return $this->catalog->randomSongs(
            $parameters->integer('size', 10, maximum: self::MAXIMUM_PAGE),
            $member,
            $parameters->optionalInteger('fromYear'),
            $parameters->optionalInteger('toYear'),
            $parameters->optional('genre'),
        );
    }

    /** @return list<array<string, mixed>> */
    private function songsByGenre(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        return $this->catalog->songsByGenre(
            $parameters->required('genre'),
            $parameters->integer('count', 10, maximum: self::MAXIMUM_PAGE),
            $parameters->integer('offset', 0),
            $member,
        );
    }

    /** @return array<string, mixed> */
    private function search(SubsonicParameters $parameters, SubsonicMember $member, bool $directories = false): array
    {
        $page = static fn (string $kind): SubsonicPage => new SubsonicPage(
            $parameters->integer($kind . 'Count', 20, maximum: self::MAXIMUM_PAGE),
            $parameters->integer($kind . 'Offset', 0),
        );

        return $this->catalog->search(
            $parameters->optional('query') ?? '',
            $page('artist'),
            $page('album'),
            $page('song'),
            $member,
            $directories,
        );
    }

    /** @return array<string, mixed> */
    private function artistInfo(SubsonicParameters $parameters, SubsonicMember $member, bool $directories = false): array
    {
        $count = $parameters->integer('count', 20, maximum: self::MAXIMUM_PAGE);

        return $this->discovery->artistInfo($parameters->id(), $count, $member, $directories) ?? throw SubsonicError::notFound();
    }

    /** @return list<array<string, mixed>> */
    private function topSongs(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $artist = $parameters->has('id') ? $parameters->id() : $parameters->required('artist');
        $count = $parameters->integer('count', 50, maximum: self::MAXIMUM_PAGE);

        return $this->discovery->topSongs($artist, $count, $member) ?? throw SubsonicError::notFound();
    }

    /** @return list<array<string, mixed>> */
    private function similarSongs(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $count = $parameters->integer('count', 50, maximum: self::MAXIMUM_PAGE);

        return $this->discovery->similarSongs($parameters->id(), $count, $member) ?? throw SubsonicError::notFound();
    }

    /** @return array{} */
    private function star(bool $starred, SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $items = [...$parameters->ids('id'), ...$parameters->ids('albumId'), ...$parameters->ids('artistId')];
        if ($items === []) {
            throw new InvalidInputException('Required parameter is missing: id, albumId or artistId');
        }
        self::assertWritable($items);

        return $this->catalog->setStar($member, $items, $starred) ? [] : throw SubsonicError::notFound();
    }

    /** @return array{} */
    private function rate(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $item = $parameters->id();
        $rating = $parameters->optionalInteger('rating') ?? throw new InvalidInputException('Required parameter is missing: rating');
        if ($rating < 0 || $rating > 5) {
            throw new InvalidInputException('Parameter must be from 0 to 5: rating');
        }
        $this->catalog->rate($member, $item, $rating);

        return [];
    }

    /** @return array{} */
    private function scrobble(SubsonicParameters $parameters, SubsonicMember $member): array
    {
        $songs = $parameters->ids('id');
        if ($songs === []) {
            throw new InvalidInputException('Required parameter is missing: id');
        }
        self::assertWritable($songs);
        if (strtolower($parameters->optional('submission') ?? 'true') === 'false') {
            return [];
        }
        $times = $parameters->all('time');
        $plays = [];
        foreach ($songs as $place => $song) {
            $plays[] = ['song' => $song, 'at' => isset($times[$place]) ? self::time($times[$place]) : null];
        }
        $client = mb_substr($parameters->optional('c') ?? 'subsonic', 0, self::MAXIMUM_CLIENT_NAME);

        return $this->catalog->scrobble($member, $plays, $client) ? [] : throw SubsonicError::notFound();
    }

    /** @param list<PublicId> $items */
    private static function assertWritable(array $items): void
    {
        if (count($items) > self::MAXIMUM_WRITES) {
            throw new InvalidInputException(sprintf('A request names at most %d items.', self::MAXIMUM_WRITES));
        }
    }

    /** @param string $milliseconds since 1 January 1970 */
    private static function time(string $milliseconds): DateTimeImmutable
    {
        if (preg_match('/\A\d{1,14}\z/', $milliseconds) !== 1) {
            throw new InvalidInputException('Parameter must be a time in milliseconds: time');
        }

        return DateTimeImmutable::createFromTimestamp((int) $milliseconds / 1000);
    }

    private function coverArt(SubsonicParameters $parameters, SubsonicMember $member): Response
    {
        $size = $parameters->integer('size', 0);
        $preset = match (true) {
            $size === 0 => null,
            $size <= 150 => 'thumb',
            $size <= 300 => 'small',
            $size <= 600 => 'medium',
            default => 'large',
        };
        $file = $this->catalog->coverArtFile($parameters->id(), $member, $preset) ?? throw SubsonicError::notFound();
        $response = new BinaryFileResponse($file['path']);
        $response->headers->set('Content-Type', $file['contentType']);
        $response->headers->set('Content-Length', (string) filesize($file['path']));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $response;
    }

    private function stream(SubsonicParameters $parameters, SubsonicAccount $account, bool $download): Response
    {
        $publicId = $parameters->id();
        try {
            $this->access->assertTrackAccess($account->userId, $publicId);
        } catch (PlaybackMediaUnavailable) {
            throw SubsonicError::notFound();
        }
        $maxBitRate = $parameters->integer('maxBitRate', 0);

        return $this->streams->deliver(
            $publicId,
            $parameters->optional('format'),
            $maxBitRate > 0 ? $maxBitRate : null,
            $download,
        );
    }

    /** @return array<string, mixed> */
    private function user(SubsonicParameters $parameters, SubsonicAccount $account): array
    {
        $parameters->assertOwnUsername($account->email);

        return [
            'username' => $account->email,
            'email' => $account->email,
            'scrobblingEnabled' => true,
            'adminRole' => in_array('ROLE_ADMIN', $account->roles, true),
            'settingsRole' => false,
            'downloadRole' => true,
            'uploadRole' => false,
            'playlistRole' => true,
            'coverArtRole' => false,
            // The protocol's one role for comments and ratings.
            'commentRole' => true,
            'podcastRole' => false,
            'streamRole' => true,
            'jukeboxRole' => false,
            'shareRole' => false,
            'videoConversionRole' => false,
            'folder' => [SubsonicCatalogService::MUSIC_FOLDER_ID],
        ];
    }

    private function authenticate(SubsonicParameters $parameters, ?string $clientAddress): SubsonicAccount
    {
        if ($parameters->has('apiKey')) {
            if (array_any(['u', 'p', 't', 's'], $parameters->has(...))) {
                throw new SubsonicError('Send either an API key or a user name, not both.', SubsonicError::CONFLICTING_AUTHENTICATION);
            }

            return $this->authentication->authenticateKey($parameters->required('apiKey'))
                ?? throw new SubsonicError('Invalid API key.', SubsonicError::INVALID_API_KEY);
        }
        $username = trim($parameters->required('u'));
        $token = $parameters->optional('t');
        $salt = $parameters->optional('s');
        if ($token !== null || $salt !== null) {
            if ($token === null || $salt === null) {
                throw new InvalidInputException('Required parameters are missing: s and t');
            }

            return self::isTooLong($username, $salt, $token)
                ? throw self::wrongCredentials()
                : $this->authentication->authenticateToken($username, $salt, $token) ?? throw self::wrongCredentials();
        }
        $password = $parameters->optional('p')
            ?? throw new InvalidInputException('Required parameter is missing: p or s and t');
        if (str_starts_with($password, 'enc:')) {
            $password = preg_match('/\Aenc:((?:[0-9a-f]{2})+)\z/i', $password, $match) === 1
                ? (string) hex2bin($match[1])
                : throw self::wrongCredentials();
        }

        return self::isTooLong($username, $password)
            ? throw self::wrongCredentials()
            : $this->authentication->authenticatePassword($username, $password, $clientAddress) ?? throw self::wrongCredentials();
    }

    private static function isTooLong(string ...$values): bool
    {
        return array_any($values, static fn (string $value): bool => strlen($value) > 255);
    }

    private static function wrongCredentials(): SubsonicError
    {
        return new SubsonicError('Wrong username or password.', SubsonicError::WRONG_CREDENTIALS);
    }
}
