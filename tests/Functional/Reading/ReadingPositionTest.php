<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Auth\Domain\Model\User;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;

final class ReadingPositionTest extends TestCase
{
    use BuildsReadingLibrary;

    private User $member;
    private Issue $issue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->issue = $this->issue($this->publication($this->library($this->member), 'Sample Weekly'), 'Sample.Weekly.Week.52.2026.pdf', pages: 60);
    }

    public function testThePageReportedByOneDeviceIsTheOpeningPageOnAnother(): void
    {
        $stored = $this->report(40, '2026-12-28T10:00:00Z');

        self::assertSame(['page' => 40, 'readAt' => null, 'updatedAt' => '2026-12-28T10:00:00+00:00'], $stored);
        self::assertSame($stored, $this->state());
        self::assertSame([$this->issue->getPublicId()->toString()], $this->unfinished());
        self::assertSame(['page' => null, 'readAt' => null, 'updatedAt' => null], $this->state($this->createAdminUser()));
    }

    public function testAnOlderReportChangesNothing(): void
    {
        $this->report(40, '2026-12-28T10:00:00.500Z');

        self::assertSame(40, $this->report(12, '2026-12-28T10:00:00.400Z')['page']);
        self::assertNull($this->report(60, '2026-12-28T09:00:00Z')['readAt']);
        self::assertSame(12, $this->report(12, '2026-12-28T10:00:00.600Z')['page']);
    }

    public function testAReportFromADeviceWhoseClockRunsAheadCountsAsNow(): void
    {
        $before = new DateTimeImmutable('-1 second');

        $stored = $this->report(40, '2036-01-01T00:00:00Z');

        self::assertGreaterThanOrEqual($before, new DateTimeImmutable($stored['updatedAt']));
        self::assertLessThanOrEqual(new DateTimeImmutable(), new DateTimeImmutable($stored['updatedAt']));
    }

    public function testTheLastPageFinishesTheIssueAndItOpensAtItsFirstPageAgain(): void
    {
        $this->report(40, '2026-12-28T10:00:00Z');

        $finished = $this->report(60, '2026-12-28T11:00:00Z');

        self::assertSame(['page' => null, 'readAt' => '2026-12-28T11:00:00+00:00', 'updatedAt' => '2026-12-28T11:00:00+00:00'], $finished);
        self::assertSame([], $this->unfinished());

        $again = $this->report(3, '2026-12-28T12:00:00Z');
        self::assertSame(3, $again['page']);
        self::assertSame('2026-12-28T11:00:00+00:00', $again['readAt']);
        self::assertSame([], $this->unfinished(), 'An issue that was read before is not unfinished.');
    }

    public function testAPagePastTheEndCountsAsTheLast(): void
    {
        self::assertSame('2026-12-28T10:00:00+00:00', $this->report(99, '2026-12-28T10:00:00Z')['readAt']);
    }

    public function testAStoredPagePastTheEndOfAReplacedFileIsTheLastOne(): void
    {
        $this->report(40, '2026-12-28T10:00:00Z');
        $this->removeFilesOf($this->issue);
        $this->copy($this->issue, 'shorter.pdf', pages: 30);

        self::assertSame(30, $this->state()['page']);
    }

    public function testMarkingByHand(): void
    {
        $path = $this->path() . '/read';
        $this->report(40, '2026-12-28T10:00:00Z');

        $read = $this->send('PUT', $path, $this->member, ['read' => true]);
        self::assertNull($read['page']);
        self::assertNotNull($read['readAt']);
        self::assertSame([], $this->unfinished());

        $unread = $this->send('PUT', $path, $this->member, ['read' => false]);
        self::assertSame([null, null], [$unread['page'], $unread['readAt']]);

        // A report from before, which another device sends late, does not bring the page back.
        $late = $this->report(40, '2026-12-28T10:00:01Z');
        self::assertSame([null, null], [$late['page'], $late['readAt']]);
        self::assertSame(['updatedAt' => $unread['updatedAt']], array_intersect_key($late, ['updatedAt' => true]));
    }

    public function testUnfinishedIssuesAreListedTheLastReadFirst(): void
    {
        $publication = $this->publications()->find($this->issue->getPublicationId());
        self::assertNotNull($publication);
        $second = $this->issue($publication, 'Sample.Weekly.Week.51.2026.pdf');
        $gone = $this->issue($publication, 'Sample.Weekly.Week.50.2026.pdf');
        $this->report(5, '2026-12-28T10:00:00Z');
        $this->report(2, '2026-12-28T11:00:00Z', $second);
        $this->report(2, '2026-12-28T12:00:00Z', $gone);
        $this->removeFilesOf($gone);

        self::assertSame([$second->getPublicId()->toString(), $this->issue->getPublicId()->toString()], $this->unfinished());
    }

    public function testInvalidReportsAreRefused(): void
    {
        foreach ([
            ['page' => 0, 'observedAt' => '2026-12-28T10:00:00Z'],
            ['page' => 1, 'observedAt' => 'yesterday'],
            ['page' => 1],
        ] as $body) {
            self::assertSame(422, $this->authenticatedRequest('PUT', $this->path() . '/position', $this->member, $body)->getStatusCode(), json_encode($body, JSON_THROW_ON_ERROR));
        }
        self::assertSame(401, $this->anonymousRequest('PUT', $this->path() . '/position', ['page' => 1, 'observedAt' => '2026-12-28T10:00:00Z'])->getStatusCode());
    }

    public function testAnIssueWhosePagesCannotBeReadTakesNoPosition(): void
    {
        $this->removeFilesOf($this->issue);
        $this->copy($this->issue, 'locked.pdf', condition: CopyCondition::Encrypted);

        $refusal = $this->assertJsonResponse(
            $this->authenticatedRequest('PUT', $this->path() . '/position', $this->member, ['page' => 1, 'observedAt' => '2026-12-28T10:00:00Z']),
            409,
        );

        self::assertStringContainsString('"reason":"encrypted"', json_encode($refusal, JSON_THROW_ON_ERROR));
    }

    /** @return array{page: ?int, readAt: ?string, updatedAt: ?string} */
    private function report(int $page, string $observedAt, ?Issue $issue = null): array
    {
        return $this->send('PUT', $this->path($issue) . '/position', $this->member, ['page' => $page, 'observedAt' => $observedAt]);
    }

    /** @return array{page: ?int, readAt: ?string, updatedAt: ?string} */
    private function state(?User $reader = null): array
    {
        return $this->read($this->path(), $reader ?? $this->member)['reading'];
    }

    /** @return list<string> */
    private function unfinished(): array
    {
        return array_column($this->read('/api/user/continue-reading', $this->member), 'publicId');
    }

    private function path(?Issue $issue = null): string
    {
        return '/api/reading/issues/' . ($issue ?? $this->issue)->getPublicId()->toString();
    }
}
