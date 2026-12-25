<?php

declare(strict_types=1);

namespace App\Metadata\Infrastructure\Api\Spotify;

use App\Metadata\Application\Settings\MetadataProvider;
use App\Metadata\Application\Settings\MetadataProviderSwitches;

use App\Shared\Infrastructure\Http\RetryAfter;
use App\Shared\Infrastructure\Swoole\Async;
use Baander\HttpClient\PublicHttpClient;
use Psr\Log\LoggerInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class SpotifyAdapter
{
    private const BASE_URL = 'https://api.spotify.com/v1';
    private const TOKEN_URL = 'https://accounts.spotify.com/api/token';
    private const TOKEN_TTL = 3600;
    /** Spotify can ask for hours; a longer pause fails the call instead of holding its process. */
    private const int MAX_RETRY_AFTER_SECONDS = 5;

    private ?string $accessToken = null;
    private int $tokenExpiresAt = 0;

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly LoggerInterface $logger,
        private readonly JsonEncoder $jsonEncoder,
        private readonly PublicHttpClient $httpClient,
        private readonly MetadataProviderSwitches $switches,
    ) {}

    /**
     * @return array<int, array{id: string, name: string, popularity: int, genres: list<string>, imageUrl: string|null}>
     */
    public function searchArtist(string $query, int $limit = 20): array
    {
        $data = $this->request('GET', '/search', [
            'q' => $query,
            'type' => 'artist',
            'limit' => (string) $limit,
        ]);

        $artists = $data['artists']['items'] ?? [];

        return array_map(
            fn(array $artist): array => [
                'id' => $artist['id'] ?? '',
                'name' => $artist['name'] ?? '',
                'popularity' => $artist['popularity'] ?? 0,
                'genres' => $artist['genres'] ?? [],
                'imageUrl' => $artist['images'][0]['url'] ?? null,
            ],
            $artists,
        );
    }

    /**
     * @return array<int, array{id: string, name: string, artist: string, releaseDate: string|null, imageUrl: string|null, popularity: int}>
     */
    public function searchAlbum(string $query, ?string $artist = null, int $limit = 20): array
    {
        $q = $artist !== null
            ? $query . ' artist:' . $artist
            : $query;

        $data = $this->request('GET', '/search', [
            'q' => $q,
            'type' => 'album',
            'limit' => (string) $limit,
        ]);

        $albums = $data['albums']['items'] ?? [];

        return array_map(
            fn(array $album): array => [
                'id' => $album['id'] ?? '',
                'name' => $album['name'] ?? '',
                'artist' => $album['artists'][0]['name'] ?? '',
                'releaseDate' => $album['release_date'] ?? null,
                'imageUrl' => $album['images'][0]['url'] ?? null,
                'popularity' => $album['popularity'] ?? 0,
            ],
            $albums,
        );
    }

    /**
     * @return array{id: string, name: string, popularity: int, genres: list<string>, imageUrl: string|null, followers: int}|null
     */
    public function getArtist(string $spotifyId): ?array
    {
        $data = $this->request('GET', '/artists/' . $spotifyId);

        if (empty($data) || !isset($data['id'])) {
            return null;
        }

        return [
            'id' => $data['id'],
            'name' => $data['name'] ?? '',
            'popularity' => $data['popularity'] ?? 0,
            'genres' => $data['genres'] ?? [],
            'imageUrl' => $data['images'][0]['url'] ?? null,
            'followers' => $data['followers']['total'] ?? 0,
        ];
    }

    /**
     * @return array<int, array{id: string, name: string, artist: string, releaseDate: string|null, imageUrl: string|null, popularity: int}>
     */
    public function getArtistAlbums(string $spotifyId, int $limit = 20): array
    {
        $data = $this->request('GET', '/artists/' . $spotifyId . '/albums', [
            'limit' => (string) $limit,
        ]);

        $albums = $data['items'] ?? [];

        return array_map(
            fn(array $album): array => [
                'id' => $album['id'] ?? '',
                'name' => $album['name'] ?? '',
                'artist' => $album['artists'][0]['name'] ?? '',
                'releaseDate' => $album['release_date'] ?? null,
                'imageUrl' => $album['images'][0]['url'] ?? null,
                'popularity' => $album['popularity'] ?? 0,
            ],
            $albums,
        );
    }

    private function authenticate(): string
    {
        if ($this->accessToken !== null && time() < $this->tokenExpiresAt) {
            return $this->accessToken;
        }
        $response = null;
        try {
            $response = $this->httpClient->request('POST', self::TOKEN_URL, ['accounts.spotify.com'], [
                'headers' => [
                    'Authorization' => 'Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'body' => http_build_query(['grant_type' => 'client_credentials']),
                'timeout' => 5,
            ]);
            $body = $this->httpClient->content($response);
        } catch (\Throwable) {
            $this->logger->error('Spotify authentication failed', ['service' => 'spotify']);
            throw new \RuntimeException('Failed to authenticate with Spotify API.');
        } finally {
            $response?->cancel();
        }
        $data = $this->jsonEncoder->decode($body, 'json');
        if (!is_array($data) || !isset($data['access_token'])) {
            $this->logger->error('Spotify authentication returned no access token', ['service' => 'spotify']);
            throw new \RuntimeException('Spotify API returned no access token.');
        }
        $this->accessToken = $data['access_token'];
        $this->tokenExpiresAt = time() + ($data['expires_in'] ?? self::TOKEN_TTL) - 30;
        $this->logger->debug('Spotify authentication successful', ['service' => 'spotify']);

        return $this->accessToken;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<array-key, mixed>
     */
    private function request(string $method, string $endpoint, array $params = []): array
    {
        $this->switches->requireEnabled(MetadataProvider::Spotify);
        $url = self::BASE_URL . $endpoint . ($params !== [] ? '?' . http_build_query($params) : '');
        $token = $this->authenticate();
        $retried = false;
        while (true) {
            $this->switches->requireEnabled(MetadataProvider::Spotify);
            $this->logger->debug('Spotify API request', ['service' => 'spotify', 'method' => $method, 'endpoint' => $endpoint]);
            $response = null;
            try {
                $response = $this->httpClient->request($method, $url, ['api.spotify.com'], [
                    'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'], 'timeout' => 10,
                ]);
                $status = $response->getStatusCode();
                $headers = $response->getHeaders(false);
                $body = $this->httpClient->content($response);
            } catch (\Throwable) {
                $this->logger->error('Spotify API request failed', ['service' => 'spotify']);

                return [];
            } finally {
                $response?->cancel();
            }
            // An error answer can have an empty or plain-text body.
            $data = json_decode($body, true);
            $data = is_array($data) ? $data : [];
            if ($status === 429 || ($data['error']['status'] ?? null) === 429) {
                $wait = RetryAfter::seconds($headers['retry-after'][0] ?? null, new \DateTimeImmutable()) ?? 1;
                if (!$retried && $wait <= self::MAX_RETRY_AFTER_SECONDS) {
                    $this->logger->info('Spotify rate limit hit, retrying', ['service' => 'spotify', 'retry_after' => $wait]);
                    Async::sleepThroughSignals($wait);
                    $retried = true;
                    continue;
                }
                $this->logger->warning('Spotify API rate limit exceeded', ['service' => 'spotify', 'retry_after' => $wait]);

                return [];
            }
            if ($status >= 300 || isset($data['error'])) {
                $this->logger->error('Spotify API returned error', ['service' => 'spotify', 'status' => $status]);

                return [];
            }

            return $data;
        }
    }
}
