<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Library\Domain\ValueObject\LibraryType;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Reading\Domain\Service\IssueNameParser;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueContents;
use App\Reading\Domain\ValueObject\IssueKind;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Transcode\PageReadersKernel;
use App\Tests\Fixtures\Transcode\WebWorkerWithTwoConnections;
use PHPUnit\Framework\TestCase;

/** Requests that wait for a page. They run in a child process (page-readers.php). */
final class PagePictureWaitTest extends TestCase
{
    /** @use WebWorkerWithTwoConnections<PageReadersKernel> */
    use WebWorkerWithTwoConnections {
        tearDown as private closeWebWorker;
    }

    private const string HASH = '0123456789abcdef';

    protected function tearDown(): void
    {
        if (isset($this->library)) {
            $this->manager->getConnection()->executeStatement('DELETE FROM page_picture_batches WHERE source_key = ?', [$this->pictureKey()]);
        }
        $this->closeWebWorker();
    }

    private function kernel(string $directory, string $databaseUrl): PageReadersKernel
    {
        return new PageReadersKernel($directory, $databaseUrl);
    }

    public function testMoreWaitingReadersThanConnectionsDoNotHoldUpAnotherRequestAndGetTheirPagesWhileTheirRowsAreLocked(): void
    {
        $this->openLibrary(LibraryType::Publication);
        $issue = '/api/reading/issues/' . $this->issue()->getPublicId()->toString();

        $answers = $this->answers('page-readers.php', basename($issue), $this->pictureKey());

        self::assertLessThan(5.0, $answers['/api/auth/me']['seconds'], 'A page is waited for 20 seconds.');
        self::assertSame(200, $answers['/api/auth/me']['status']);
        foreach ([1, 9, 17, 25] as $page) {
            $answer = $answers[$issue . '/pages/' . $page];
            self::assertSame([200, 'image/jpeg'], [$answer['status'], $answer['type']]);
        }
        $failed = $answers[$issue . '/pages/33'];
        self::assertSame([502, 'page_not_drawn'], [$failed['status'], $failed['reason']]);
    }

    private function issue(): Issue
    {
        $file = $this->directory . '/library/Sample.Weekly.Week.52.2026.pdf';
        file_put_contents($file, '%PDF');

        $publications = $this->service('test.' . PublicationRepositoryInterface::class, PublicationRepositoryInterface::class);
        $publication = Publication::create($this->library->getId(), 'sample weekly', 'Sample Weekly');
        $publications->add($publication);
        $issue = Issue::create($publication, new IssueNameParser()->parse(basename($file))->designation, IssueKind::Magazine);
        $publications->addIssue($issue);
        $publications->addCopy(IssueCopy::create(
            issueId: $issue->getId(),
            libraryId: $this->library->getId(),
            path: $file,
            relativePath: basename($file),
            hash: self::HASH,
            size: 4,
            nameRead: true,
            contents: new IssueContents(CopyCondition::Readable, array_fill(0, 40, [595.0, 842.5])),
        ));
        $this->manager->getConnection()->insert('library_file_index', [
            'id' => Uuid::v7()->toString(),
            'library_id' => $this->library->getId()->toString(),
            'path' => $file,
            'hash' => self::HASH,
            'size' => 4,
            'extension' => 'pdf',
            'modified_at' => filemtime($file),
            'discovered_at' => '2026-12-29 12:00:00+00',
        ]);

        return $issue;
    }

    private function pictureKey(): string
    {
        return substr(hash('sha256', $this->library->getId()->toString() . ':' . self::HASH . ':2'), 0, 16);
    }
}
