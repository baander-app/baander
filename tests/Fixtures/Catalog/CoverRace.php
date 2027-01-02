<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Catalog;

use App\Catalog\Application\Command\Cover\CoverOwner;
use App\Catalog\Application\Command\Cover\RemoveCoverCommand;
use App\Catalog\Application\Command\Cover\SetCoverCommand;
use App\Catalog\Application\CommandHandler\Cover\RemoveCoverHandler;
use App\Catalog\Application\CommandHandler\Cover\SetCoverHandler;
use App\Catalog\Application\Port\MetadataContentReaderPortInterface;
use App\Catalog\Application\Service\CoverOwners;
use App\Filesystem\Mime\MimeDetector;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Media\Infrastructure\Storage\FlysystemStorage;
use App\Metadata\Application\Command\ExtractAlbumCoverCommand;
use App\Metadata\Application\CommandHandler\ExtractAlbumCoverHandler;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use Baander\MediaMetadata\Model\CoverArt;
use Baander\MediaMetadata\Model\ExtractedMetadata;
use Doctrine\ORM\EntityManager;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/** The production handlers of covers over a disposable schema, with a storage of their own, for the child processes that run them. */
final class CoverRace
{
    /**
     * Stores a picture as the cover of an album or artist, as an administrator does.
     *
     * @return array{stored: true}|array{notFound: true}
     */
    public static function set(EntityManager $manager, CoverOwner $owner, string $publicId): array
    {
        return self::withStorage(static function (string $directory) use ($manager, $owner, $publicId): array {
            $services = MatchApplyRace::services($manager, null);
            $handler = new SetCoverHandler(
                new CoverOwners($services['albums'], $services['artists']),
                $services['images'],
                new FlysystemStorage($directory),
                new MimeDetector(),
                $services['transaction'],
                $services['discarder'],
                new NullLogger(),
            );
            file_put_contents("{$directory}/cover.png", self::picture());
            try {
                $handler(new SetCoverCommand($owner, $publicId, "{$directory}/cover.png"));
            } catch (NotFoundException) {
                return ['notFound' => true];
            }

            return ['stored' => true];
        });
    }

    /** @return array{removed: true}|array{notFound: true} */
    public static function remove(EntityManager $manager, CoverOwner $owner, string $publicId): array
    {
        $services = MatchApplyRace::services($manager, null);
        try {
            new RemoveCoverHandler(new CoverOwners($services['albums'], $services['artists']), $services['discarder'], $services['transaction'])(new RemoveCoverCommand($owner, $publicId));
        } catch (NotFoundException) {
            return ['notFound' => true];
        }

        return ['removed' => true];
    }

    /**
     * Takes the cover of the album from the picture in a file of it.
     *
     * @return array{files: int} how many pictures the storage holds then
     */
    public static function extract(EntityManager $manager, Uuid $album): array
    {
        return self::withStorage(static function (string $directory) use ($manager, $album): array {
            $services = MatchApplyRace::services($manager, null);
            $reader = new readonly class (self::picture()) implements MetadataContentReaderPortInterface {
                public function __construct(private string $picture)
                {
                }

                public function readMetadata(string $path): ExtractedMetadata
                {
                    $metadata = new ExtractedMetadata();
                    $metadata->setPictures([new CoverArt(CoverArt::TYPE_COVER_FRONT, 'image/png', 'Cover', $this->picture, 2, 2)]);

                    return $metadata;
                }
            };
            $files = new class implements LibraryMediaFileResolverInterface {
                public function resolve(Uuid $libraryId, string $absolutePath): string
                {
                    return __FILE__;
                }

                public function resolveInAnyLibrary(string $absolutePath): string
                {
                    return __FILE__;
                }
            };
            new ExtractAlbumCoverHandler($reader, $services['songs'], $services['albums'], $services['images'], new FlysystemStorage($directory), $manager, new NullLogger(), $files)(
                new ExtractAlbumCoverCommand($album),
            );

            return ['files' => count(glob("{$directory}/images/album/*/*") ?: [])];
        });
    }

    /**
     * @template T
     * @param \Closure(string): T $run
     * @return T
     */
    private static function withStorage(\Closure $run): mixed
    {
        $directory = sys_get_temp_dir() . '/cover-race-' . bin2hex(random_bytes(6));
        mkdir($directory);
        try {
            return $run($directory);
        } finally {
            new Filesystem()->remove($directory);
        }
    }

    private static function picture(): string
    {
        $canvas = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($canvas);

        return (string) ob_get_clean();
    }
}
