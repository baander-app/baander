<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Auth\Domain\Model\User;
use App\Media\Application\Port\ImagePortInterface;
use App\Media\Domain\Model\Image;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Tests\Functional\TestCase;

final class ReadingCatalogTest extends TestCase
{
    use BuildsReadingLibrary;

    public function testPublicationsAreListedByTitleWithTheirCountsAndNewestIssue(): void
    {
        $member = $this->createTestUser();
        $library = $this->library($member);
        $weekly = $this->publication($library, 'Sample Weekly');
        $read = $this->issue($weekly, 'Sample.Weekly.Week.50.2026.pdf');
        $newest = $this->issue($weekly, 'Sample.Weekly.Week.52.2026.pdf', pages: 40);
        $this->issue($weekly, 'Sample.Weekly.Week.51.2026.pdf');
        $gone = $this->issue($weekly, 'Sample.Weekly.Week.53.2026.pdf');
        $this->removeFilesOf($gone);
        $this->issue($this->publication($library, 'Another Daily'), 'Another.Daily.17.12.2026.pdf');
        $this->removeFilesOf($this->issue($this->publication($library, 'Lost Title'), 'Lost.Title.17.12.2026.pdf'));
        $this->send('PUT', "/api/reading/issues/{$read->getPublicId()->toString()}/read", $member, ['read' => true]);

        $response = $this->authenticatedRequest('GET', '/api/reading/publications?library=' . $library->getPublicId()->toString(), $member);
        $page = $this->assertJsonResponse($response, 200, 'data');

        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => 2], $page['meta']);
        self::assertSame(['Another Daily', 'Sample Weekly'], array_column($page['data'], 'title'));
        self::assertEquals(
            [
                'publicId' => $weekly->getState()->publicId->toString(),
                'title' => 'Sample Weekly',
                'rightToLeft' => false,
                'language' => null,
                'libraryPublicId' => $library->getPublicId()->toString(),
                'issueCount' => 3,
                'unreadCount' => 2,
                'startedCount' => 0,
                'loved' => false,
                'latestIssue' => [
                    'publicId' => $newest->getPublicId()->toString(),
                    'publication' => ['publicId' => $weekly->getState()->publicId->toString(), 'title' => 'Sample Weekly', 'rightToLeft' => false, 'language' => null],
                    'kind' => 'magazine',
                    'designation' => ['date' => null, 'week' => 52, 'number' => null, 'year' => 2026, 'name' => null],
                    'pageCount' => 40,
                    'coverUrl' => null,
                    'state' => 'readable',
                    'reading' => ['page' => null, 'readAt' => null, 'updatedAt' => null],
                    'libraryPublicId' => $library->getPublicId()->toString(),
                ],
            ],
            $page['data'][1],
        );
        self::assertEquals($page['data'][1], $this->read('/api/reading/publications/' . $weekly->getState()->publicId->toString(), $member));
        self::assertSame(['Sample Weekly'], array_column($this->read('/api/reading/publications?q=WEEKLY', $member), 'title'));
    }

    public function testAComicSaysWhatItIsAndItsNeighboursAreInTheOrderOfItsNumbers(): void
    {
        $member = $this->createTestUser();
        $tales = $this->publication($this->library($member), 'Sample Tales');
        $tales->setDirection(true);
        $this->publications()->save($tales);
        // The month of an issue and the weeks of a year say nothing about the order of a comic.
        $issues = array_map(
            fn (string $file): string => $this->issue($tales, $file)->getPublicId()->toString(),
            ['Sample Tales 012 (July 2019).cbz', 'Sample Tales 013 - The Return (2019).cbr', 'Sample Tales 014 (March 2019).cbz', 'Sample Tales 009 (2019).cbz'],
        );
        $path = '/api/reading/publications/' . $tales->getState()->publicId->toString();

        self::assertTrue($this->read($path, $member)['rightToLeft']);
        $listed = $this->read($path . '/issues', $member);
        self::assertSame([$issues[2], $issues[1], $issues[0], $issues[3]], array_column($listed, 'publicId'));
        self::assertSame(['comic', 'comic', 'comic', 'comic'], array_column($listed, 'kind'));

        $comic = $this->read('/api/reading/issues/' . $issues[1], $member);
        self::assertSame(['publicId' => $tales->getState()->publicId->toString(), 'title' => 'Sample Tales', 'rightToLeft' => true, 'language' => null], $comic['publication']);
        self::assertSame(['date' => null, 'week' => null, 'number' => 13, 'year' => 2019, 'name' => 'The Return'], $comic['designation']);
        self::assertSame(['comic', 'cbr', false], [$comic['kind'], $comic['fileType'], $comic['hasText']]);
        self::assertSame(
            ['publicId' => $issues[2], 'kind' => 'comic', 'designation' => ['date' => '2019-03', 'week' => null, 'number' => 14, 'year' => 2019, 'name' => null]],
            $comic['next'],
        );
        self::assertSame($issues[0], $comic['previous']['publicId']);
        self::assertSame('The Return', $this->read('/api/reading/issues/' . $issues[2], $member)['previous']['designation']['name']);
    }

    public function testAMemberSeesNothingOfALibraryTheyCannotOpen(): void
    {
        $stranger = $this->createTestUser();
        $this->library($stranger);
        $publication = $this->publication($this->library(), 'Sample Weekly');
        $issue = $this->issue($publication, 'Sample.Weekly.Week.52.2026.pdf')->getPublicId()->toString();

        self::assertSame([], $this->read('/api/reading/publications', $stranger));
        foreach ([
            ['GET', '/api/reading/publications/' . $publication->getState()->publicId->toString(), []],
            ['GET', '/api/reading/publications/' . $publication->getState()->publicId->toString() . '/issues', []],
            ['GET', "/api/reading/issues/$issue", []],
            ['PUT', "/api/reading/issues/$issue/position", ['page' => 1, 'observedAt' => '2026-12-29T10:00:00Z']],
            ['PUT', "/api/reading/issues/$issue/read", ['read' => true]],
        ] as [$method, $path, $body]) {
            self::assertSame(404, $this->authenticatedRequest($method, $path, $stranger, $body)->getStatusCode(), "$method $path");
        }
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM reading_positions WHERE user_id = ?', [$stranger->getId()->toString()]));
    }

    public function testIssuesAreListedNewestFirstAndWithoutThoseWhoseFilesAreGone(): void
    {
        $member = $this->createTestUser();
        $publication = $this->publication($this->library($member), 'Sample Monthly');
        foreach ([
            'Sample.Monthly.Nr.7.pdf',
            'Sample.Monthly.Nr.12.pdf',
            'Collected Essays.pdf',
            'Sample.Monthly.Week.52.2026.pdf',
            'Sample.Monthly.Nr.3.2026.pdf',
            'Sample.Monthly.January.2027.pdf',
            'Sample.Monthly.19.December.2026.pdf',
        ] as $file) {
            $this->issue($publication, $file);
        }
        $this->removeFilesOf($this->issue($publication, 'Sample.Monthly.February.2027.pdf'));
        $path = '/api/reading/publications/' . $publication->getState()->publicId->toString() . '/issues';

        $issues = $this->read($path, $member);

        self::assertSame(
            [
                ['date' => '2027-01', 'week' => null, 'number' => null, 'year' => 2027, 'name' => null],
                ['date' => null, 'week' => 52, 'number' => null, 'year' => 2026, 'name' => null],
                ['date' => '2026-12-19', 'week' => null, 'number' => null, 'year' => 2026, 'name' => null],
                ['date' => null, 'week' => null, 'number' => 3, 'year' => 2026, 'name' => null],
                ['date' => null, 'week' => null, 'number' => null, 'year' => null, 'name' => null],
                ['date' => null, 'week' => null, 'number' => 12, 'year' => null, 'name' => null],
                ['date' => null, 'week' => null, 'number' => 7, 'year' => null, 'name' => null],
            ],
            array_column($issues, 'designation'),
        );
        $second = $this->assertJsonResponse($this->authenticatedRequest('GET', $path . '?page=2&limit=3', $member), 200, 'data');
        self::assertSame(array_slice(array_column($issues, 'publicId'), 3, 3), array_column($second['data'], 'publicId'));
        self::assertSame(['current_page' => 2, 'last_page' => 3, 'per_page' => 3, 'total' => 7], $second['meta']);
        self::assertSame(400, $this->authenticatedRequest('GET', $path . '?limit=101', $member)->getStatusCode());
    }

    public function testAnIssueNamesTheOnesBeforeAndAfterItInItsTitle(): void
    {
        $member = $this->createTestUser();
        $library = $this->library($member);
        $weekly = $this->publication($library, 'Sample Weekly');
        $oldest = $this->issue($weekly, 'Sample.Weekly.Week.51.2026.pdf');
        $gone = $this->issue($weekly, 'Sample.Weekly.Week.52.2026.pdf');
        $middle = $this->issue($weekly, 'Sample.Weekly.Week.53.2026.pdf');
        $newest = $this->issue($weekly, 'Sample.Weekly.Week.1.2027.pdf');
        $this->issue($this->publication($library, 'Another Daily'), 'Another.Daily.30.12.2026.pdf');
        $this->removeFilesOf($gone);
        $beside = static fn (Issue $issue, int $week, int $year): array => [
            'publicId' => $issue->getPublicId()->toString(),
            'kind' => 'magazine',
            'designation' => ['date' => null, 'week' => $week, 'number' => null, 'year' => $year, 'name' => null],
        ];
        $neighbours = function (Issue $issue, User $reader): array {
            $detail = $this->read('/api/reading/issues/' . $issue->getPublicId()->toString(), $reader);

            return [$detail['previous'], $detail['next']];
        };

        self::assertSame([null, $beside($middle, 53, 2026)], $neighbours($oldest, $member));
        self::assertSame([$beside($oldest, 51, 2026), $beside($newest, 1, 2027)], $neighbours($middle, $member));
        self::assertSame([$beside($middle, 53, 2026), null], $neighbours($newest, $member));
        self::assertSame([$beside($oldest, 51, 2026), $beside($middle, 53, 2026)], $neighbours($gone, $this->createAdminUser()));
    }

    public function testAnIssueShowsItsBestCopy(): void
    {
        $member = $this->createTestUser();
        $administrator = $this->createAdminUser();
        $library = $this->library($member);
        $cover = Image::create('images/publication/cover.jpg', 'jpg', 'image/jpeg', 10, 1200, 1700, 'publication', libraryId: $library->getId());
        static::getContainer()->get(ImagePortInterface::class)->save($cover);
        $issue = $this->issue($this->publication($library, 'Sample Weekly'), 'Sample.Weekly.Week.52.2026.pdf', pages: 3);
        $this->copy($issue, 'large.pdf', pages: 4, size: 9000);
        $best = $this->copy($issue, 'with-text.pdf', pages: 5, hasText: true, size: 2000, cover: $cover->getId());
        $this->copy($issue, 'with-text-but-gone.pdf', pages: 6, hasText: true, size: 99_000, available: false);
        $this->copy($issue, 'damaged.pdf', condition: CopyCondition::Damaged, size: 99_000);
        $path = '/api/reading/issues/' . $issue->getPublicId()->toString();

        $detail = $this->read($path, $member);

        self::assertSame(5, $detail['pageCount']);
        self::assertEquals(array_fill(0, 5, [595, 842.5]), $detail['pageSizes']);
        self::assertTrue($detail['hasText']);
        self::assertSame('/api/images/' . $cover->getPublicId()->toString() . '/file', $detail['coverUrl']);
        self::assertSame('readable', $detail['state']);
        self::assertIsBool($detail['canDownload']);
        self::assertArrayNotHasKey('copies', $detail);
        self::assertSame(
            ['with-text.pdf', 'large.pdf', 'Sample.Weekly.Week.52.2026.pdf', 'damaged.pdf', 'with-text-but-gone.pdf'],
            array_column($this->read($path, $administrator)['copies'], 'path'),
        );
        self::assertEquals(
            ['publicId' => $best->getPublicId()->toString(), 'path' => 'with-text.pdf', 'size' => 2000, 'available' => true, 'hasText' => true, 'pageCount' => 5],
            $this->read($path, $administrator)['copies'][0],
        );
    }

    public function testAnIssueWithoutAFileIsThereForAdministratorsOnly(): void
    {
        $member = $this->createTestUser();
        $issue = $this->issue($this->publication($this->library($member), 'Sample Weekly'), 'Sample.Weekly.Week.52.2026.pdf');
        $this->removeFilesOf($issue);
        $path = '/api/reading/issues/' . $issue->getPublicId()->toString();

        self::assertSame(404, $this->authenticatedRequest('GET', $path, $member)->getStatusCode());
        self::assertSame('unavailable', $this->read($path, $this->createAdminUser())['state']);
    }
}
