<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Library\Infrastructure\Doctrine\Repository\LibraryRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;

final class LibraryIntroAnalysisPersistenceTest extends TestCase
{
    use OwnershipPersistenceHarness;

    public function testIntroAnalysisIsOffUntilItIsTurnedOnAndTheChoiceIsStored(): void
    {
        $id = Uuid::v7();
        $this->manager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO libraries (id, public_id, name, slug, path, type, created_at, updated_at)
                VALUES (:id, :public, 'Television', :slug, :path, 'tv_show', clock_timestamp(), clock_timestamp())
                SQL,
            ['id' => $id->toString(), 'public' => new PublicId()->toString(), 'slug' => 'television-' . $id->toString(), 'path' => '/media/' . $id->toString()],
        );
        $repository = new LibraryRepository($this->manager, new NativeClock());
        $library = $repository->findByUuid($id);
        self::assertNotNull($library);
        self::assertFalse($library->isIntroAnalysisEnabled());

        $library->setIntroAnalysisEnabled(true);
        $repository->save($library);
        $this->manager->clear();

        self::assertTrue($repository->findByUuid($id)?->isIntroAnalysisEnabled());
    }
}
