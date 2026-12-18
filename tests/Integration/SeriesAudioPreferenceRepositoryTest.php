<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Infrastructure\Doctrine\Repository\TvCatalogRepository;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261218090000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use App\UserPreference\Domain\Model\AudioChoice;
use App\UserPreference\Infrastructure\Doctrine\Entity\SeriesAudioPreferenceEntity;
use App\UserPreference\Infrastructure\Doctrine\Repository\SeriesAudioPreferenceRepository;

final class SeriesAudioPreferenceRepositoryTest extends TestCase
{
    use OwnershipPersistenceHarness;

    public function testFirstSaveRetryVersionsIsolationAndReset(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $series = $this->series();
        $secondSeries = $this->series();
        $store = new SeriesAudioPreferenceRepository($this->manager->getConnection());
        $choice = AudioChoice::track('dan', 6, false);
        self::assertNull($store->find($owner, $series)->choice);
        self::assertSame(1, $store->save($owner, $series, $choice, 0)->version);
        self::assertSame(1, $store->save($owner, $series, $choice, 0)->version);
        self::assertNull($store->find($other, $series)->choice);
        self::assertNull($store->find($owner, $secondSeries)->choice);
        self::assertSame('da', $store->find($owner, $series)->choice?->language);
        self::assertSame(6, $store->find($owner, $series)->choice?->channels);
        self::assertFalse($store->find($owner, $series)->choice?->commentary);
        self::assertSame(2, $store->save($owner, $series, AudioChoice::track('en', 8, true), 1)->version);
        self::assertSame('en', $store->find($owner, $series)->choice?->language);
        self::assertTrue($store->find($owner, $series)->choice?->commentary);
        self::assertNull($store->reset($owner, $series, 2)->choice);
        self::assertNull($store->reset($owner, $series, 2)->choice);
    }

    public function testResetDoesNotRecycleVersionsForAStaleDevice(): void
    {
        $owner = $this->createUser();
        $series = $this->series();
        $store = new SeriesAudioPreferenceRepository($this->manager->getConnection());
        $store->save($owner, $series, AudioChoice::track('en', 2, false), 0);
        self::assertSame(2, $store->reset($owner, $series, 1)->version);
        self::assertSame(3, $store->save($owner, $series, AudioChoice::track('da', 6, false), 2)->version);
        $this->expectException(ConflictException::class);
        $store->reset($owner, $series, 1);
    }

    public function testCompetingFirstChoiceCannotReplaceWinner(): void
    {
        $owner = $this->createUser();
        $series = $this->series();
        $store = new SeriesAudioPreferenceRepository($this->manager->getConnection());
        $store->save($owner, $series, AudioChoice::track('en', 2, false), 0);
        $this->expectException(ConflictException::class);
        $store->save($owner, $series, AudioChoice::track('da', 6, false), 0);
    }

    public function testStaleResetCannotDeleteNewSelection(): void
    {
        $owner = $this->createUser();
        $series = $this->series();
        $store = new SeriesAudioPreferenceRepository($this->manager->getConnection());
        $store->save($owner, $series, AudioChoice::track('en', 2, false), 0);
        $store->save($owner, $series, AudioChoice::track('da', 6, false), 1);
        try {
            $store->reset($owner, $series, 1);
            self::fail('A stale reset was accepted.');
        } catch (ConflictException) {
            self::assertSame(2, $store->find($owner, $series)->version);
        }
    }

    public function testMappingAndOwnerDeletionKeepOwnershipConstraints(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $series = $this->series();
        $connection = $this->manager->getConnection();
        $store = new SeriesAudioPreferenceRepository($connection);
        $store->save($owner, $series, AudioChoice::track('da', 6, false), 0);
        $store->save($other, $series, AudioChoice::track('en', 2, false), 0);
        $this->assertScalarUuidOwners([SeriesAudioPreferenceEntity::class => ['userId', 'user_id']]);
        $this->assertDeclaredForeignKeysMatchCatalog(['member_series_audio_preferences' => ['user_id', 'fk_member_series_audio_preferences_user_id']]);
        $this->assertSchemaComparisonIsClean(['member_series_audio_preferences']);
        $connection->executeStatement('DELETE FROM tv_series WHERE id = ?', [$series->toString()]);
        self::assertNull($store->find($owner, $series)->choice);
        self::assertNull($store->find($other, $series)->choice);
        $secondSeries = $this->series();
        $store->save($owner, $secondSeries, AudioChoice::track('da', 6, false), 0);
        $this->deleteUser($owner);
        self::assertNull($store->find($owner, $secondSeries)->choice);
    }

    public function testRollbackDiscardsTheSavedIntent(): void
    {
        $owner = $this->createUser();
        $series = $this->series();
        $connection = $this->manager->getConnection();
        $store = new SeriesAudioPreferenceRepository($connection);
        $connection->beginTransaction();
        $store->save($owner, $series, AudioChoice::track('da', 6, false), 0);
        $connection->rollBack();
        self::assertNull($store->find($owner, $series)->choice);
    }

    public function testTwoConnectionsSerializeFirstSaveAndSeeRollback(): void
    {
        $schema = 'audio_preferences_' . bin2hex(random_bytes(8));
        $first = ArtistImportIdentityRace::connect('public');
        $second = null;
        try {
            $first->executeStatement('CREATE SCHEMA ' . $schema);
            $first->executeStatement('SET search_path TO ' . $schema . ', public');
            $first->executeStatement('CREATE TABLE users (id UUID PRIMARY KEY)');
            $first->executeStatement('CREATE TABLE tv_series (id UUID PRIMARY KEY)');
            $first->beginTransaction();
            require_once dirname(__DIR__, 2) . '/migrations/Version20261218090000.php';
            $migration = new Version20261218090000($first, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $first->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
            $first->commit();
            $member = Uuid::generate();
            $series = Uuid::generate();
            $first->executeStatement('INSERT INTO users VALUES (?)', [$member->toString()]);
            $first->executeStatement('INSERT INTO tv_series VALUES (?)', [$series->toString()]);
            $second = ArtistImportIdentityRace::connect($schema);
            $second->executeStatement("SET lock_timeout = '100ms'");
            $writer = new SeriesAudioPreferenceRepository($first);
            $contender = new SeriesAudioPreferenceRepository($second);
            $first->beginTransaction();
            $writer->save($member, $series, AudioChoice::track('en', 2, false), 0);
            self::assertNull($contender->find($member, $series)->choice);
            try {
                $contender->save($member, $series, AudioChoice::track('da', 6, false), 0);
                self::fail('Concurrent first insert bypassed the unique key lock.');
            } catch (DriverException $error) {
                self::assertSame('55P03', $error->getSQLState());
            }
            $first->commit();
            self::assertSame('en', $contender->find($member, $series)->choice?->language);
            self::assertSame(1, $contender->save($member, $series, AudioChoice::track('en', 2, false), 0)->version);
            $first->beginTransaction();
            $writer->save($member, $series, AudioChoice::track('da', 6, false), 1);
            $first->rollBack();
            self::assertSame('en', $contender->find($member, $series)->choice?->language);
            self::assertSame(1, $contender->find($member, $series)->version);
        } finally {
            $second?->close();
            while ($first->isTransactionActive()) {
                $first->rollBack();
            }
            $first->executeStatement('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
            $first->close();
        }
    }

    private function series(): Uuid
    {
        $suffix = Uuid::generate()->toString();
        $library = new LibraryEntity('Audio ' . $suffix, $suffix, '/media/baander.app/' . $suffix, 'tv_show', 'local');
        $this->manager->persist($library);
        $this->manager->flush();
        $series = TvSeries::create($library->getId(), 'Audio series', 'Audio series');
        $catalog = new TvCatalogRepository($this->manager);
        $catalog->saveSeries($series);
        $catalog->flush();
        return $series->getId();
    }
}
