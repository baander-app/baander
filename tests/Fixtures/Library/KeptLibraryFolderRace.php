<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Library;

use App\Library\Application\Service\AbandonedLibraryFolders;
use App\Library\Infrastructure\Filesystem\KeptLibraryFolders;
use App\Library\Infrastructure\Doctrine\Repository\LibraryRepository;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Infrastructure\Swoole\AsyncSleeper;
use Doctrine\ORM\EntityManager;
use Psr\Log\NullLogger;

/** The production clean-up of KeptLibraryFolderRaceTest and its child process, each over its own PostgreSQL session. */
final class KeptLibraryFolderRace
{
    public static function folders(string $storage): KeptLibraryFolders
    {
        return new KeptLibraryFolders($storage, new AsyncSleeper());
    }

    public static function abandonedFolders(EntityManager $manager, LibraryRepository $libraries, string $storage): AbandonedLibraryFolders
    {
        $transaction = new readonly class ($manager) implements TransactionPortInterface {
            public function __construct(private EntityManager $manager)
            {
            }

            public function run(callable $operation): mixed
            {
                return $this->manager->getConnection()->transactional(static fn (): mixed => $operation());
            }
        };

        return new AbandonedLibraryFolders($libraries, self::folders($storage), $transaction, new NullLogger());
    }
}
