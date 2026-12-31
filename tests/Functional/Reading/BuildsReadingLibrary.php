<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Reading\Domain\Service\ComicNameParser;
use App\Reading\Domain\Service\IssueFileNaming;
use App\Reading\Domain\Service\IssueNameParser;
use App\Reading\Domain\Service\PublicationTitleKey;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueContents;
use App\Reading\Domain\ValueObject\IssueFileType;
use App\Reading\Domain\ValueObject\ParsedIssueName;
use App\Reading\Domain\ValueObject\StatedIssue;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Stores publications as an import would, without files on disk. */
trait BuildsReadingLibrary
{
    private function library(User ...$members): Library
    {
        $slug = 'magazines-' . (random_bytes(4) |> bin2hex(...));
        $library = Library::create('Magazines', new LibrarySlug($slug), new LibraryPath('/media/' . $slug), LibraryType::Publication, FilesystemType::Local);
        static::getContainer()->get(LibraryRepositoryInterface::class)->save($library);
        foreach ($members as $member) {
            static::getContainer()->get(LibraryAccessPortInterface::class)->grant(Uuid::fromString($member->getId()->toString()), $library->getId());
        }

        return $library;
    }

    private function publication(Library $library, string $title): Publication
    {
        $publication = Publication::create($library->getId(), new PublicationTitleKey()->of($title), $title);
        $this->publications()->add($publication);

        return $publication;
    }

    /** An issue with one copy, named and designated by the file, which is a comic when its extension says so. */
    private function issue(Publication $publication, string $file, int $pages = 3, ?StatedIssue $stated = null): Issue
    {
        $issue = Issue::create($publication, self::named($file, $stated)->designation, IssueFileType::of($file)->kind());
        $this->publications()->addIssue($issue);
        $this->copy($issue, $file, $pages, stated: $stated);

        return $issue;
    }

    private function copy(
        Issue $issue,
        string $file,
        int $pages = 3,
        CopyCondition $condition = CopyCondition::Readable,
        bool $hasText = false,
        int $size = 1000,
        ?Uuid $cover = null,
        bool $available = true,
        bool $fullyRead = true,
        ?StatedIssue $stated = null,
    ): IssueCopy {
        $path = $this->connection()->fetchOne('SELECT path FROM libraries WHERE id = ?', [$issue->getLibraryId()->toString()]) . '/' . $file;
        $hash = random_bytes(32) |> bin2hex(...);
        $copy = IssueCopy::create(
            issueId: $issue->getId(),
            libraryId: $issue->getLibraryId(),
            path: $path,
            relativePath: $file,
            hash: $hash,
            size: $size,
            nameRead: self::named($file, $stated)->hasIssue(),
            contents: new IssueContents(
                $condition,
                $condition === CopyCondition::Readable ? array_fill(0, $pages, [595.0, 842.5]) : [],
                $hasText,
                coverImageId: $cover,
                fullyRead: $fullyRead,
                stated: $stated,
            ),
        );
        $this->publications()->addCopy($copy);
        $this->connection()->insert('library_file_index', [
            'id' => Uuid::v7()->toString(),
            'library_id' => $issue->getLibraryId()->toString(),
            'path' => $path,
            'hash' => $hash,
            'size' => $size,
            'extension' => pathinfo($file, PATHINFO_EXTENSION),
            'modified_at' => 1_798_500_000,
            'discovered_at' => '2026-12-29 12:00:00+00',
            'available' => $available,
        ], ['available' => ParameterType::BOOLEAN]);

        return $copy;
    }

    private static function named(string $file, ?StatedIssue $stated): ParsedIssueName
    {
        $magazines = new IssueNameParser();

        return new IssueFileNaming($magazines, new ComicNameParser($magazines))->of($file, $stated);
    }

    /** What a scan records when the files of an issue are gone. */
    private function removeFilesOf(Issue $issue): void
    {
        $this->connection()->executeStatement(
            'UPDATE library_file_index file SET available = FALSE FROM issue_copies copy WHERE copy.path = file.path AND copy.library_id = file.library_id AND copy.issue_id = ?',
            [$issue->getId()->toString()],
        );
    }

    private function publications(): PublicationRepositoryInterface
    {
        return static::getContainer()->get(PublicationRepositoryInterface::class);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    /** @return array<array-key, mixed> the `data` of an answer */
    private function read(string $path, User $member): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $member), 200, 'data')['data'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<array-key, mixed> the `data` of an answer
     */
    private function send(string $method, string $path, User $member, array $body): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest($method, $path, $member, $body), 200, 'data')['data'];
    }
}
