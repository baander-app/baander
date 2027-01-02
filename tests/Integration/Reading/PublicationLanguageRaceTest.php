<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reading;

use App\Reading\Application\DTO\TitleToRead;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueContents;
use App\Reading\Infrastructure\Doctrine\PublicationLanguageStore;
use App\Reading\Infrastructure\Doctrine\Repository\PublicationRepository;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Reading\RacesReadingWrites;
use App\Tests\Support\FixtureTables;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/** A round finds the language of a title beside an import and a member, and neither of them waits for the other. */
final class PublicationLanguageRaceTest extends TestCase
{
    use RacesReadingWrites {
        setUp as private setUpIssues;
    }

    protected function setUp(): void
    {
        $this->setUpIssues();
        FixtureTables::copy($this->observer, ['issue_page_texts', 'issue_copy_recognitions']);
        $copy = IssueCopy::create(
            issueId: $this->issues[0]->getId(),
            libraryId: $this->issues[0]->getLibraryId(),
            path: '/media/Sample.Weekly.Week.52.2026.pdf',
            relativePath: 'Sample.Weekly.Week.52.2026.pdf',
            hash: 'hash',
            size: 1000,
            nameRead: true,
            contents: new IssueContents(CopyCondition::Readable, [[595.0, 842.0]], hasText: true, fullyRead: true),
        );
        $publications = new PublicationRepository($this->reading);
        $publications->addCopy($copy);
        $publications->replaceText($copy, [str_repeat('hun blev her efter mødet, og det er ikke noget nyt ', 100)]);
    }

    public function testARoundWritesBesideAnImportThatHoldsTheLibrary(): void
    {
        $import = new PublicationRepository(ArtistImportIdentityRace::entityManager($this->gate));
        $this->gate->beginTransaction();
        $import->lockLibrary($this->publication->getLibraryId());
        $read = $import->find($this->publication->getId()) ?? self::fail('The title is there.');

        self::assertSame(['done' => true, 'delay' => 100], $this->finish($this->startWrite('find-language')));
        self::assertSame('da', $this->language());

        $read->turnRightToLeft();
        $import->save($read);
        $this->gate->commit();
        self::assertSame('da', $this->language(), 'The import had read the title before the round wrote it.');
        self::assertTrue($this->observer->fetchOne('SELECT right_to_left FROM publications'));
    }

    public function testARoundLeavesATitleThatAnImportIsWritingForLater(): void
    {
        $import = new PublicationRepository(ArtistImportIdentityRace::entityManager($this->gate));
        $this->gate->beginTransaction();
        $import->lockLibrary($this->publication->getLibraryId());
        $this->publication->turnRightToLeft();
        $import->save($this->publication);

        self::assertSame(['done' => true, 'delay' => 5_000], $this->finish($this->startWrite('find-language')));
        self::assertNull($this->language());

        $this->gate->commit();
        self::assertSame(['done' => true, 'delay' => 100], $this->finish($this->startWrite('find-language')));
        self::assertSame('da', $this->language());
    }

    public function testNeitherAMemberNorAnImportWaitsForARound(): void
    {
        $this->gate->beginTransaction();
        $round = new PublicationLanguageStore(ArtistImportIdentityRace::entityManager($this->gate));
        self::assertTrue($round->keep(new TitleToRead($this->publication->getId(), new DateTimeImmutable()), 'da'));

        $read = $this->startWrite('mark-read', $this->member['id']->toString(), $this->publication->getState()->publicId->toString());
        self::assertTrue($this->finish($read)['done'] ?? false);
        // A correction holds the library as an import does.
        self::assertSame(['done' => true], $this->finish($this->startJoin($this->issues[0], $this->issues[1])));
        $this->gate->commit();
        self::assertSame('da', $this->language());
    }

    private function language(): ?string
    {
        return $this->observer->fetchOne('SELECT language FROM publications');
    }
}
