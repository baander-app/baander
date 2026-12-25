<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog\Interface\Console;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Media\Application\Port\StoragePortInterface;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The movie artwork routes and app:movie:artwork:* commands run the same use case against real
 * image storage and report the same outcomes.
 */
final class MovieArtworkCommandsTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        $storage = static::getContainer()->get(StoragePortInterface::class);
        $paths = $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT path FROM images WHERE imageable_type = 'movie'",
        );
        foreach ($paths as $path) {
            $storage->delete((string) $path);
        }
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function testUploadingReplacingAndRemovingMovieArtworkWorksOnBothPaths(): void
    {
        $admin = $this->createAdminUser();
        $movie = $this->movie();

        $first = $this->uploadOverHttp($admin, $movie, 'poster', $this->jpeg(4, 6), 200)['data'];
        self::assertSame(['publicId', 'url', 'size', 'width', 'height'], array_keys($first));
        self::assertSame('/api/images/' . $first['publicId'] . '/file', $first['url']);
        self::assertSame($first['url'], $this->movieEntity($movie)->getPosterUrl());
        self::assertContains('posterUrl', $this->movieEntity($movie)->getLockedFields());

        $firstPath = $this->imagePath($first['publicId']);
        self::assertNotNull($firstPath);
        self::assertFileExists($this->storage()->resolve($firstPath));
        $this->client->request('GET', $first['url'], [], [], [BaanderHeader::TestUserId->serverKey() => $admin->getId()->toString()]);
        $served = $this->client->getResponse();
        self::assertSame(200, $served->getStatusCode());
        self::assertInstanceOf(BinaryFileResponse::class, $served);

        $second = $this->uploadOverHttp($admin, $movie, 'poster', $this->jpeg(8, 6), 200)['data'];
        self::assertNull($this->imagePath($first['publicId']));
        self::assertFileDoesNotExist($this->storage()->resolve($firstPath));
        self::assertSame($second['url'], $this->movieEntity($movie)->getPosterUrl());

        $backdrop = $this->command('app:movie:artwork:set');
        $backdropFile = $this->jpeg(16, 9);
        self::assertSame(Command::SUCCESS, $backdrop->execute([
            'public-id' => $movie, 'kind' => 'backdrop', 'path' => $backdropFile, '--json' => true,
        ]), $backdrop->getDisplay());
        $backdropData = json_decode($backdrop->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('/api/images/' . $backdropData['publicId'] . '/file', $backdropData['url']);
        self::assertSame($backdropData['url'], $this->movieEntity($movie)->getBackdropUrl());
        self::assertContains('backdropUrl', $this->movieEntity($movie)->getLockedFields());
        self::assertFileExists($backdropFile, 'the shell file is copied, not moved');

        $remove = $this->command('app:movie:artwork:remove');
        self::assertSame(Command::SUCCESS, $remove->execute([
            'public-id' => $movie, 'kind' => 'poster', '--force' => true,
        ], ['interactive' => false]), $remove->getDisplay());
        self::assertNull($this->movieEntity($movie)->getPosterUrl());
        self::assertNull($this->imagePath($second['publicId']));

        $this->client->request(
            'DELETE',
            '/api/movies/' . $movie . '/artwork/backdrop',
            [],
            [],
            [BaanderHeader::TestUserId->serverKey() => $admin->getId()->toString()],
        );
        self::assertSame(204, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->movieEntity($movie)->getBackdropUrl());
        self::assertNull($this->imagePath($backdropData['publicId']));
    }

    public function testDeletingAMovieDeletesItsUploadedPosterAndBackdrop(): void
    {
        $admin = $this->createAdminUser();
        $movie = $this->movie();
        $other = $this->movie();
        $deleted = [
            $this->uploadOverHttp($admin, $movie, 'poster', $this->jpeg(4, 6), 200)['data']['publicId'],
            $this->uploadOverHttp($admin, $movie, 'backdrop', $this->jpeg(16, 9), 200)['data']['publicId'],
        ];
        $kept = $this->uploadOverHttp($admin, $other, 'poster', $this->jpeg(4, 6), 200)['data']['publicId'];
        $files = array_map(fn (string $image): string => $this->storage()->resolve((string) $this->imagePath($image)), $deleted);
        array_map(self::assertFileExists(...), $files);

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/movies/' . $movie, $admin), 200, 'data');

        self::assertSame([null, null], array_map($this->imagePath(...), $deleted));
        array_map(self::assertFileDoesNotExist(...), $files);
        self::assertFileExists($this->storage()->resolve((string) $this->imagePath($kept)));
    }

    public function testRejectedMovieArtworkChangesNothing(): void
    {
        $admin = $this->createAdminUser();
        $movie = $this->movie();
        $text = $this->temporaryFile('not an image');

        $rejected = $this->uploadOverHttp($admin, $movie, 'poster', $text, 422);
        self::assertSame('Unsupported image type "text/plain". Allowed: jpeg, png, webp.', $rejected['error']['message']);
        self::assertNull($this->movieEntity($movie)->getPosterUrl());

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/movies/' . $movie . '/artwork/poster', $admin), 404);
        foreach (['banner' => $movie, 'poster' => 'not-valid'] as $kind => $publicId) {
            $this->client->request(
                'POST',
                sprintf('/api/movies/%s/artwork/%s', $publicId, $kind),
                [],
                ['image' => new UploadedFile($this->jpeg(2, 2), 'poster.jpg', 'image/jpeg', null, true)],
                [BaanderHeader::TestUserId->serverKey() => $admin->getId()->toString()],
            );
            $this->assertJsonResponse($this->client->getResponse(), 422);
        }
        $this->assertSame(0, (int) $this->entityManager->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM images WHERE imageable_type = 'movie'",
        ));
    }

    /** @return array<string, mixed> */
    private function uploadOverHttp(User $admin, string $movie, string $kind, string $file, int $status): array
    {
        $this->client->request(
            'POST',
            sprintf('/api/movies/%s/artwork/%s', $movie, $kind),
            [],
            ['image' => new UploadedFile($file, 'artwork.jpg', 'image/jpeg', null, true)],
            [BaanderHeader::TestUserId->serverKey() => $admin->getId()->toString()],
        );

        return $this->assertJsonResponse($this->client->getResponse(), $status);
    }

    private function movie(): string
    {
        $suffix = bin2hex(random_bytes(8));
        $library = new LibraryEntity('Movie artwork fixture', 'movie-artwork-' . $suffix, '/tmp/movie-artwork-' . $suffix, 'movie', 'local');
        $movie = new MovieEntity(new PublicId(), $library, 'Movie artwork fixture');
        $this->entityManager->persist($library);
        $this->entityManager->persist($movie);
        $this->entityManager->flush();

        return $movie->getPublicId()->toString();
    }

    private function movieEntity(string $publicId): MovieEntity
    {
        $movie = $this->entityManager->getRepository(MovieEntity::class)->findOneBy(['publicId' => PublicId::fromString($publicId)]);
        self::assertInstanceOf(MovieEntity::class, $movie);
        $this->entityManager->refresh($movie);

        return $movie;
    }

    private function imagePath(string $imagePublicId): ?string
    {
        $path = $this->entityManager->getConnection()->fetchOne('SELECT path FROM images WHERE public_id = ?', [$imagePublicId]);

        return is_string($path) ? $path : null;
    }

    private function jpeg(int $width, int $height): string
    {
        $path = $this->temporaryFile('');
        $canvas = imagecreatetruecolor($width, $height);
        self::assertNotFalse($canvas);
        imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($canvas, random_int(0, 255), 40, 90));
        imagejpeg($canvas, $path);

        return $path;
    }

    private function temporaryFile(string $contents): string
    {
        $path = sys_get_temp_dir() . '/baander-movie-artwork-' . bin2hex(random_bytes(6));
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function storage(): StoragePortInterface
    {
        return static::getContainer()->get(StoragePortInterface::class);
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester((new Application($this->client->getKernel()))->find($name));
    }
}
