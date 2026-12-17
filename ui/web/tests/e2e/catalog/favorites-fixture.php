<?php

declare(strict_types=1);

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Dotenv\Dotenv;

$repository = dirname(__DIR__, 5);
require $repository . '/tests/Fixtures/LiveUpdates/capacity-fixture.php';

/**
 * The live capacity run, plus an artist credited on the run's album and song, and a second member
 * who loves all three but has lost access to the run's library. The artist carries the run in its
 * name, so cleanup finds it without a manifest of its own.
 */
final readonly class FavoritesFixture
{
    public function __construct(private Connection $connection, private LiveCapacityFixture $base)
    {
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    public function execute(array $command): array
    {
        return match ($command['op'] ?? '') {
            'create' => $this->create($command),
            'cleanup' => $this->cleanup($command),
            default => $this->base->execute($command),
        };
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function create(array $command): array
    {
        $manifest = $this->base->execute($command);
        $artist = ['id' => (string) new Uuid(), 'publicId' => (string) new PublicId(), 'name' => self::artistName($manifest['run'])];
        $outsider = $manifest['users'][1]['id'];
        $this->connection->transactional(function () use ($manifest, $artist, $outsider): void {
            $now = (new DateTimeImmutable())->format('Y-m-d H:i:s.uP');
            $this->connection->insert('artists', [
                'id' => $artist['id'], 'public_id' => $artist['publicId'], 'name' => $artist['name'], 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach (['album', 'song'] as $kind) {
                $this->connection->insert('artist_' . $kind, [
                    'id' => (string) new Uuid(), 'artist_id' => $artist['id'], $kind . '_id' => $manifest[$kind]['id'],
                    'role' => 'primary', 'credited_name' => $artist['name'],
                ]);
            }
            $this->connection->delete('user_library_access', ['user_id' => $outsider, 'library_id' => $manifest['library']['id']]);
            foreach (['song' => $manifest['song']['id'], 'album' => $manifest['album']['id'], 'artist' => $artist['id']] as $kind => $id) {
                $this->connection->insert($kind . '_loves', [$kind . '_id' => $id, 'user_id' => $outsider, 'loved_at' => $now]);
            }
        });

        return $manifest + ['artist' => $artist];
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function cleanup(array $command): array
    {
        $this->connection->delete('artists', ['name' => self::artistName((string) ($command['run'] ?? ''))]);

        return $this->base->execute($command);
    }

    private static function artistName(string $run): string
    {
        return 'Favorite artist ' . $run;
    }
}

(new Dotenv())->bootEnv($repository . '/.env');
$mediaStorage = $_SERVER['MEDIA_STORAGE_PATH'] ?? $_ENV['MEDIA_STORAGE_PATH'] ?? getenv('MEDIA_STORAGE_PATH');
if (!is_string($mediaStorage) || !str_starts_with($mediaStorage, '/')) {
    throw new RuntimeException('Fixture requires an absolute configured MEDIA_STORAGE_PATH.');
}
$url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL');
$connection = DriverManager::getConnection(
    (new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse((string) $url),
);
$connection->executeStatement("SET TIME ZONE 'UTC'");
$redis = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL');
$base = new LiveCapacityFixture($connection, $repository . '/var/live-capacity', rtrim($mediaStorage, '/') . '/.live-capacity', new RedisClientFactory((string) $redis));
$fixture = new FavoritesFixture($connection, $base);

try {
    while (($line = fgets(STDIN)) !== false) {
        $command = [];
        try {
            $command = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $receipt = $fixture->execute($command);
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
