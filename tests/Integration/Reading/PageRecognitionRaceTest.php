<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reading;

use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueContents;
use App\Reading\Infrastructure\Doctrine\Repository\PublicationRepository;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Reading\RacesReadingWrites;
use App\Tests\Support\FixtureTables;
use PHPUnit\Framework\TestCase;

/** Words that were recognized are about to be stored while an import replaces the file that they were read from. */
final class PageRecognitionRaceTest extends TestCase
{
    use RacesReadingWrites {
        setUp as private setUpIssues;
    }

    private const string PATH = '/media/Sample.Weekly.Week.52.2026.pdf';

    private IssueCopy $copy;

    protected function setUp(): void
    {
        $this->setUpIssues();
        FixtureTables::copy($this->observer, ['issue_page_texts', 'issue_copy_recognitions']);
        $this->copy = IssueCopy::create(
            issueId: $this->issues[0]->getId(),
            libraryId: $this->issues[0]->getLibraryId(),
            path: self::PATH,
            relativePath: basename(self::PATH),
            hash: 'former',
            size: 1000,
            nameRead: true,
            contents: new IssueContents(CopyCondition::Readable, [[595.0, 842.0]], fullyRead: true),
        );
        new PublicationRepository($this->reading)->addCopy($this->copy);
        $this->writer->executeStatement(
            "INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at, available) VALUES (gen_random_uuid(), ?, ?, 'former', 1000, 'pdf', 1798500000, now(), TRUE)",
            [$this->issues[0]->getLibraryId()->toString(), self::PATH],
        );
    }

    public function testWordsOfTheFormerFileAreNotStoredBesideTheNewOne(): void
    {
        $import = new PublicationRepository(ArtistImportIdentityRace::entityManager($this->gate));
        $this->gate->beginTransaction();
        $import->lockLibrary($this->issues[0]->getLibraryId());
        $this->gate->executeStatement("UPDATE library_file_index SET hash = 'new'");
        $keep = $this->startWrite('keep-words', $this->issues[0]->getLibraryId()->toString(), $this->copy->getId()->toString(), self::PATH, 'former');
        $this->awaitWait($keep, advisory: true);

        $this->copy->replaceContents('new', 2000, new IssueContents(CopyCondition::Readable, [[595.0, 842.0]], fullyRead: true), nameRead: true);
        $import->replaceText($this->copy, ['']);
        $import->saveCopy($this->copy);
        $this->gate->commit();

        self::assertSame(['done' => true], $this->finish($keep));
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM issue_page_texts'));
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM issue_copy_recognitions'), 'The page of the new file waits.');
        self::assertFalse($this->observer->fetchOne('SELECT has_recognized_text FROM issue_copies'));
    }

    public function testAnImportThatFollowsRemovesTheWords(): void
    {
        $keep = $this->startWrite('keep-words', $this->issues[0]->getLibraryId()->toString(), $this->copy->getId()->toString(), self::PATH, 'former');
        self::assertSame(['done' => true], $this->finish($keep));
        self::assertSame('gammel', $this->observer->fetchOne('SELECT text FROM issue_page_texts'));
        self::assertTrue($this->observer->fetchOne('SELECT has_recognized_text FROM issue_copies'));

        new PublicationRepository($this->reading)->replaceText($this->copy, ['']);

        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM issue_page_texts'));
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM issue_copy_recognitions'));
        self::assertFalse($this->observer->fetchOne('SELECT has_recognized_text FROM issue_copies'));
    }
}
