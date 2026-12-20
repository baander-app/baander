<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller\Subsonic;

use App\Auth\Application\DTO\SubsonicAccount;
use App\Auth\Application\Port\SubsonicAuthenticationInterface;
use App\Catalog\Application\Service\SubsonicCatalogService;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Subsonic-compatible REST API. It authenticates the protocol's query parameters itself on the
 * public firewall, resolves the account's library scope through the catalog ports, and serves
 * the same authorized media paths as the first-party API; no browser cookie or DPoP token is read.
 */
#[Route('/rest', name: 'subsonic_')]
final class SubsonicController
{
    public function __construct(
        private readonly SubsonicAuthenticationInterface $authentication,
        private readonly SubsonicCatalogService $catalog,
        private readonly PlaybackMediaAccessInterface $access,
        private readonly SubsonicStreamService $streams,
    ) {
    }

    #[Route('/{method}', name: 'rest', requirements: ['method' => '[A-Za-z0-9_.]+'], methods: ['GET', 'POST'])]
    public function handle(string $method, Request $request): Response
    {
        $parameters = array_replace($request->query->all(), $request->request->all());
        $format = $this->format($parameters);
        $method = preg_replace('/\.view$/i', '', $method) ?? $method;

        try {
            $account = $this->authenticate($parameters);
        } catch (InvalidInputException $error) {
            return SubsonicResponse::error(10, $error->getMessage(), $format);
        }
        if ($account === null) {
            return SubsonicResponse::error(40, 'Wrong username or password.', $format);
        }
        $scope = $this->catalog->scopeFor($account->userId);
        $client = $this->param($parameters, 'c') ?? 'baander';

        try {
            return $this->dispatch($method, $parameters, $format, $account, $scope, $client);
        } catch (InvalidInputException $error) {
            return SubsonicResponse::error(10, $error->getMessage(), $format);
        }
    }

    /**
     * @param array<string, mixed> $parameters
     * @param LibraryReadScope $scope
     */
    private function dispatch(
        string $method,
        array $parameters,
        string $format,
        SubsonicAccount $account,
        LibraryReadScope $scope,
        string $client,
    ): Response {
        return match (strtolower($method)) {
            'ping' => SubsonicResponse::ok([], $format),
            'getlicense' => SubsonicResponse::ok(['license' => ['valid' => true]], $format),
            'getopensubsonicextensions' => SubsonicResponse::ok(['openSubsonicExtensions' => []], $format),
            'getmusicfolders' => SubsonicResponse::ok($this->catalog->folders(), $format),
            'getartists' => SubsonicResponse::ok(['artists' => $this->catalog->artists($scope)], $format),
            'getindexes' => SubsonicResponse::ok(['indexes' => $this->catalog->indexes($scope)], $format),
            'getartist' => $this->artist($parameters, $format, $scope),
            'getalbum' => $this->album($parameters, $format, $scope),
            'getsong' => $this->song($parameters, $format, $scope),
            'getalbumlist', 'getalbumlist2' => $this->albumList($method, $parameters, $format, $account, $scope),
            'getrandomsongs' => $this->randomSongs($parameters, $format, $scope),
            'search2', 'search3' => $this->search($method, $parameters, $format, $scope),
            'getstarred', 'getstarred2' => $this->starred($method, $format, $account, $scope),
            'star', 'unstar' => $this->star(strtolower($method) === 'star', $parameters, $format, $account, $scope),
            'scrobble' => $this->scrobble($parameters, $format, $account, $scope, $client),
            'getgenres' => SubsonicResponse::ok(['genres' => $this->catalog->genres($scope)], $format),
            'getlyrics' => $this->lyrics($parameters, $format, $scope),
            'getmusicdirectory' => $this->musicDirectory($parameters, $format, $scope),
            'getcoverart' => $this->coverArt($parameters, $format, $scope),
            'stream' => $this->stream($parameters, $format, $account, false),
            'download' => $this->stream($parameters, $format, $account, true),
            'getplaylists' => SubsonicResponse::ok(['playlists' => ['playlist' => []]], $format),
            'getplaylist' => SubsonicResponse::error(70, 'Requested data was not found.', $format),
            'getuser' => SubsonicResponse::ok(['user' => [
                'username' => $account->email,
                'email' => $account->email,
                'name' => $account->name,
                'scrobblingEnabled' => false,
                'adminRole' => in_array('ROLE_ADMIN', $account->roles, true),
                'settingsRole' => false,
                'downloadRole' => false,
                'uploadRole' => false,
                'playlistRole' => false,
                'coverArtRole' => false,
                'commentRole' => false,
                'podcastRole' => false,
                'streamRole' => true,
                'jukeboxRole' => false,
                'shareRole' => false,
                'videoConversionRole' => false,
            ]], $format),
            'getscanstatus' => SubsonicResponse::ok(['scanStatus' => ['scanning' => false, 'count' => 0]], $format),
            default => SubsonicResponse::error(0, 'Unknown method: ' . $method, $format),
        };
    }

    /** @param array<string, mixed> $parameters */
    private function albumList(
        string $method,
        array $parameters,
        string $format,
        SubsonicAccount $account,
        LibraryReadScope $scope,
    ): Response {
        $type = $this->required($parameters, 'type');
        $size = $this->integer($parameters, 'size', 10, 0, 500);
        $offset = $this->integer($parameters, 'offset', 0, 0, PHP_INT_MAX);
        $fromYear = $this->integer($parameters, 'fromYear', 0, 0, 9999);
        $toYear = $this->integer($parameters, 'toYear', 0, 0, 9999);
        $albums = $this->catalog->albumList($type, $size, $offset, $scope, $account->userId, $fromYear, $toYear, $this->param($parameters, 'genre'));

        return SubsonicResponse::ok([
            strtolower($method) === 'getalbumlist' ? 'albumList' : 'albumList2' => ['album' => $albums],
        ], $format);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param LibraryReadScope $scope
     */
    private function randomSongs(array $parameters, string $format, LibraryReadScope $scope): Response
    {
        $size = $this->integer($parameters, 'size', 10, 0, 500);

        return SubsonicResponse::ok(['randomSongs' => ['song' => $this->catalog->randomSongs($size, $scope, $this->param($parameters, 'genre'))]], $format);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param LibraryReadScope $scope
     */
    private function search(string $method, array $parameters, string $format, LibraryReadScope $scope): Response
    {
        $query = $this->required($parameters, 'query');
        $result = $this->catalog->search(
            $query,
            $this->integer($parameters, 'artistCount', 20, 0, 500),
            $this->integer($parameters, 'artistOffset', 0, 0, PHP_INT_MAX),
            $this->integer($parameters, 'albumCount', 20, 0, 500),
            $this->integer($parameters, 'albumOffset', 0, 0, PHP_INT_MAX),
            $this->integer($parameters, 'songCount', 20, 0, 500),
            $this->integer($parameters, 'songOffset', 0, 0, PHP_INT_MAX),
            $scope,
        );

        return SubsonicResponse::ok([
            strtolower($method) === 'search2' ? 'searchResult2' : 'searchResult3' => $result,
        ], $format);
    }

    private function starred(string $method, string $format, SubsonicAccount $account, LibraryReadScope $scope): Response
    {
        return SubsonicResponse::ok([
            strtolower($method) === 'getstarred' ? 'starred' : 'starred2' => $this->catalog->starred($account->userId, $scope),
        ], $format);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param LibraryReadScope $scope
     */
    private function star(bool $starred, array $parameters, string $format, SubsonicAccount $account, LibraryReadScope $scope): Response
    {
        $ids = [];
        foreach (['id', 'songId', 'albumId', 'artistId'] as $name) {
            $value = $this->param($parameters, $name);
            if ($value === null) {
                continue;
            }
            foreach (explode(',', $value) as $id) {
                if (trim($id) !== '') {
                    $ids[] = trim($id);
                }
            }
        }
        if ($ids === [] || !$this->catalog->setStar($account->userId, $scope, $ids, $starred)) {
            return SubsonicResponse::error(70, 'Requested data was not found.', $format);
        }

        return SubsonicResponse::ok([], $format);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param LibraryReadScope $scope
     */
    private function scrobble(array $parameters, string $format, SubsonicAccount $account, LibraryReadScope $scope, string $client): Response
    {
        if (strtolower($this->param($parameters, 'submission') ?? 'true') === 'false') {
            return SubsonicResponse::ok([], $format);
        }
        $id = $this->required($parameters, 'id');
        $publicId = $this->publicId($id);
        if ($publicId === null || !$this->catalog->scrobble($account->userId, $publicId, $scope, $client)) {
            return SubsonicResponse::error(70, 'Requested data was not found.', $format);
        }

        return SubsonicResponse::ok([], $format);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param LibraryReadScope $scope
     */
    private function lyrics(array $parameters, string $format, LibraryReadScope $scope): Response
    {
        $lyrics = $this->catalog->lyrics(
            $this->param($parameters, 'artist') ?? '',
            $this->param($parameters, 'title') ?? '',
            $scope,
        );

        return SubsonicResponse::ok(['lyrics' => $lyrics ?? []], $format);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param LibraryReadScope $scope
     */
    private function musicDirectory(array $parameters, string $format, LibraryReadScope $scope): Response
    {
        $publicId = $this->requiredPublicId($parameters, 'id');
        $directory = $this->catalog->musicDirectory($publicId, $scope);

        return $directory === null
            ? SubsonicResponse::error(70, 'Requested data was not found.', $format)
            : SubsonicResponse::ok(['directory' => $directory], $format);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param LibraryReadScope $scope
     */
    private function coverArt(array $parameters, string $format, LibraryReadScope $scope): Response
    {
        $publicId = $this->requiredPublicId($parameters, 'id');
        $size = $this->integer($parameters, 'size', 0, 0, 10000);
        $preset = match (true) {
            $size > 0 && $size <= 150 => 'thumb',
            $size > 150 && $size <= 300 => 'small',
            $size > 300 && $size <= 600 => 'medium',
            $size > 600 => 'large',
            default => null,
        };
        $file = $this->catalog->coverArtFile($publicId, $scope, $preset);
        if ($file === null) {
            return SubsonicResponse::error(70, 'Requested data was not found.', $format);
        }
        $response = new BinaryFileResponse($file['path']);
        $response->headers->set('Content-Type', $file['contentType']);
        $response->headers->set('Content-Length', (string) filesize($file['path']));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $response;
    }

    /** @param array<string, mixed> $parameters */
    private function stream(array $parameters, string $format, SubsonicAccount $account, bool $download): Response
    {
        $publicId = $this->requiredPublicId($parameters, 'id');
        try {
            $this->access->assertTrackAccess($account->userId, $publicId);
        } catch (PlaybackMediaUnavailable) {
            return SubsonicResponse::error(70, 'Requested data was not found.', $format);
        }
        $maxBitRate = $this->integer($parameters, 'maxBitRate', 0, 0, 10000);

        return $this->streams->deliver(
            $publicId,
            $format,
            $this->param($parameters, 'format'),
            $maxBitRate > 0 ? $maxBitRate : null,
            $download,
        );
    }

    /**
     * @param array<string, mixed> $parameters
     * @param LibraryReadScope $scope
     */
    private function artist(array $parameters, string $format, LibraryReadScope $scope): Response
    {
        $artist = $this->catalog->artist($this->requiredPublicId($parameters, 'id'), $scope);

        return $artist === null
            ? SubsonicResponse::error(70, 'Requested data was not found.', $format)
            : SubsonicResponse::ok(['artist' => $artist], $format);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param LibraryReadScope $scope
     */
    private function album(array $parameters, string $format, LibraryReadScope $scope): Response
    {
        $album = $this->catalog->album($this->requiredPublicId($parameters, 'id'), $scope);

        return $album === null
            ? SubsonicResponse::error(70, 'Requested data was not found.', $format)
            : SubsonicResponse::ok(['album' => $album], $format);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param LibraryReadScope $scope
     */
    private function song(array $parameters, string $format, LibraryReadScope $scope): Response
    {
        $song = $this->catalog->song($this->requiredPublicId($parameters, 'id'), $scope);

        return $song === null
            ? SubsonicResponse::error(70, 'Requested data was not found.', $format)
            : SubsonicResponse::ok(['song' => $song], $format);
    }

    /** @param array<string, mixed> $parameters */
    private function authenticate(array $parameters): ?SubsonicAccount
    {
        $username = trim($this->param($parameters, 'u') ?? '');
        if ($username === '' || strlen($username) > 255) {
            throw new InvalidInputException('Required parameter is missing: u');
        }
        $token = $this->param($parameters, 't');
        $salt = $this->param($parameters, 's');
        if ($token !== null && $token !== '' || $salt !== null && $salt !== '') {
            if ($token === null || $token === '' || $salt === null || $salt === '') {
                throw new InvalidInputException('Required parameters are missing: s and t');
            }
            if (strlen($salt) > 255 || strlen($token) > 255) {
                return null;
            }

            return $this->authentication->authenticateToken($username, $salt, $token);
        }
        $password = $this->param($parameters, 'p');
        if ($password !== null && $password !== '') {
            if (str_starts_with($password, 'enc:')) {
                $decoded = hex2bin(substr($password, 4));
                if ($decoded === false) {
                    return null;
                }
                $password = $decoded;
            }
            if (strlen($password) > 255) {
                return null;
            }

            return $this->authentication->authenticatePassword($username, $password);
        }
        if ($this->param($parameters, 'apiKey') !== null) {
            throw new InvalidInputException('API key authentication is not supported.');
        }
        throw new InvalidInputException('Required parameter is missing: p or s and t');
    }

    /** @param array<string, mixed> $parameters */
    private function format(array $parameters): string
    {
        $format = strtolower($this->param($parameters, 'f') ?? '');

        return in_array($format, ['json', 'jsonp'], true) ? 'json' : 'xml';
    }

    /** @param array<string, mixed> $parameters */
    private function required(array $parameters, string $name): string
    {
        $value = $this->param($parameters, $name);
        if ($value === null || $value === '') {
            throw new InvalidInputException('Required parameter is missing: ' . $name);
        }

        return $value;
    }

    /** @param array<string, mixed> $parameters */
    private function requiredPublicId(array $parameters, string $name): PublicId
    {
        $value = $this->required($parameters, $name);
        $publicId = $this->publicId($value);
        if ($publicId === null) {
            throw new InvalidInputException('Invalid public ID for parameter: ' . $name);
        }

        return $publicId;
    }

    private function publicId(string $value): ?PublicId
    {
        try {
            return PublicId::fromString($value);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @param array<string, mixed> $parameters */
    private function param(array $parameters, string $name): ?string
    {
        $value = $parameters[$name] ?? null;
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    /** @param array<string, mixed> $parameters */
    private function integer(array $parameters, string $name, int $default, int $minimum, int $maximum): int
    {
        $value = $this->param($parameters, $name);
        if ($value === null || $value === '') {
            return $default;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw new InvalidInputException('Parameter must be an integer: ' . $name);
        }

        return max($minimum, min((int) $value, $maximum));
    }
}
