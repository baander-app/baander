<?php

declare(strict_types=1);

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Dotenv\Dotenv;

$repository = dirname(__DIR__, 5);
require $repository . '/tests/Fixtures/Playback/video-fixture.php';

(new Dotenv())->bootEnv($repository . '/.env');
$absolutePath = static function (string $key): string {
    $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);
    if (!is_string($value) || !str_starts_with($value, '/')) {
        throw new RuntimeException($key . ' must be an absolute configured path.');
    }

    return rtrim($value, '/');
};
$url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL');
$connection = DriverManager::getConnection(
    (new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse((string) $url),
);
$connection->executeStatement("SET TIME ZONE 'UTC'");
$root = $repository . '/var/playback-video';
$mediaRoot = $absolutePath('MEDIA_STORAGE_PATH') . '/.playback-video';
$redis = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL');
$base = new LiveCapacityFixture($connection, $root, $mediaRoot, new RedisClientFactory((string) $redis));
$fixture = new PlaybackVideoFixture($connection, $base, $root, $mediaRoot, $absolutePath('CONVERT_STORAGE_PATH'));
$poster = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

try {
    while (($line = fgets(STDIN)) !== false) {
        $command = [];
        try {
            $command = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $receipt = $fixture->execute($command);
            if (($command['op'] ?? '') === 'create') {
                $franchiseId = (int) hexdec(substr(hash('sha256', $receipt['run']), 0, 7)) + 1;
                $franchiseName = 'Owned movie series ' . $receipt['run'];
                $connection->transactional(static function () use ($connection, $receipt, $poster, $franchiseId, $franchiseName): void {
                    foreach ([$receipt, $receipt['successor']] as $index => $movie) {
                        $year = 2020 + $index;
                        $connection->update('movies', [
                            'year' => $year,
                            'release_date' => $year . '-01-01',
                            'poster_url' => $poster,
                            'backdrop_url' => $poster,
                            'tmdb_collection_id' => $franchiseId,
                            'collection_name' => $franchiseName,
                        ], ['id' => $movie['movie']['id']]);
                    }
                    $now = (new DateTimeImmutable())->format('Y-m-d H:i:s.uP');
                    $connection->insert('resume_positions', [
                        'id' => Uuid::v7()->toString(),
                        'user_id' => $receipt['users'][0]['id'],
                        'video_id' => $receipt['video']['id'],
                        'origin_placement_id' => $receipt['videoPlacementId'],
                        'origin_movie_id' => $receipt['movie']['id'],
                        'position_seconds' => 12,
                        'last_played_at' => $now,
                        'reported_at' => $now,
                    ]);
                    $connection->insert('media_activities', [
                        'id' => Uuid::v7()->toString(),
                        'public_id' => new PublicId()->toString(),
                        'user_id' => $receipt['users'][0]['id'],
                        'activity_type' => 'play',
                        'movie_id' => $receipt['movie']['id'],
                        'play_count' => 1,
                        'last_played_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                });
                $receipt['franchise'] = ['collectionId' => $franchiseId, 'name' => $franchiseName];
            }
            $response = [
                'requestId' => $command['requestId'] ?? null,
                'op' => $command['op'] ?? null,
                'run' => $receipt['run'] ?? $command['run'] ?? null,
                'ok' => true,
                'complete' => true,
                'receipt' => $receipt,
            ];
        } catch (Throwable $error) {
            $response = [
                'requestId' => $command['requestId'] ?? null,
                'op' => $command['op'] ?? null,
                'run' => $command['run'] ?? null,
                'ok' => false,
                'complete' => true,
                'error' => $error->getMessage(),
            ];
        }
        fwrite(STDOUT, json_encode($response, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        fflush(STDOUT);
    }
} finally {
    $base->close();
}
