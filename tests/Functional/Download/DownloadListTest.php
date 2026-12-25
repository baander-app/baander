<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\User;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

/** A member lists every download, those the server works on or keeps, or those that never reached a device. */
final class DownloadListTest extends TestCase
{
    use DownloadSources;

    private const string URI = '/api/downloads';

    /** A download in each state, the cancelled and the released one twice, oldest first. */
    private const array ENDINGS = [
        'queued' => "state = 'queued', reason = 'slot'",
        'preparing' => "state = 'preparing', reason = NULL",
        'paused' => "state = 'paused', reason = 'live_playback'",
        'ready' => "state = 'ready', reason = NULL",
        'fetched' => "state = 'fetched', reason = NULL, fetched_at = clock_timestamp()",
        'expired' => "state = 'expired', reason = NULL, fetched_at = clock_timestamp()",
        'failed' => "state = 'failed', reason = 'encode_failed'",
        'cancelled by the member' => "state = 'cancelled', reason = 'member'",
        'cancelled by an administrator' => "state = 'cancelled', reason = 'admin'",
        'released unfetched' => "state = 'released', reason = NULL",
        'released after a device had it' => "state = 'released', reason = NULL, fetched_at = clock_timestamp()",
    ];

    /** @param list<string> $names */
    #[TestWith(['', ['released after a device had it', 'released unfetched', 'cancelled by an administrator', 'cancelled by the member', 'failed', 'expired', 'fetched', 'ready', 'paused', 'preparing', 'queued']])]
    #[TestWith(['?list=kept', ['fetched', 'ready', 'paused', 'preparing', 'queued']])]
    #[TestWith(['?list=undelivered', ['released unfetched', 'cancelled by an administrator', 'failed']])]
    public function testEachListHasItsDownloadsNewestFirstAndCountsTheUndeliveredOnes(string $query, array $names): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $other = $this->viewer($library);
        $video = $this->video($library);
        $theirs = $this->download($other, $video, $this->device($other));
        $this->ended($theirs, self::ENDINGS['failed']);
        $device = $this->device($member);
        $downloads = array_map(fn (string $ending): string => $this->ended($this->download($member, $video, $device), $ending), self::ENDINGS);

        $answer = $this->answer($member, $query);

        $nameOf = array_flip($downloads);
        $listed = array_column($answer['data'], 'id');
        self::assertSame($names, array_map(static fn (string $id): string => $nameOf[$id] ?? $id, $listed));
        self::assertSame(['nextCursor' => null, 'undelivered' => 3], $answer['meta']);
    }

    public function testADeviceNarrowsTheListAndItsCount(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        [$computer, $tablet] = [$this->device($member), $this->device($member)];
        $this->ended($this->download($member, $video, $computer), self::ENDINGS['failed']);
        $kept = $this->download($member, $video, $tablet)->toString();

        $toTablet = '&device=' . $tablet->toString();
        $listed = $this->answer($member, '?list=kept' . $toTablet);

        self::assertSame([[$kept], 0], [array_column($listed['data'], 'id'), $listed['meta']['undelivered']]);
        self::assertSame([], $this->answer($member, '?list=undelivered' . $toTablet)['data']);
        self::assertSame(1, $this->answer($member, '?list=kept')['meta']['undelivered']);
    }

    public function testAListComesInPagesThatNoOtherDownloadMoves(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $failed = [];
        for ($i = 0; $i < 5; $i++) {
            $failed[] = $this->download($member, $video, $device) |> (fn (PublicId $download): string => $this->ended($download, self::ENDINGS['failed']));
            $this->download($member, $video, $device);
        }
        $newestFirst = array_reverse($failed);

        $first = $this->answer($member, '?list=undelivered&limit=2');
        $this->ended($this->download($member, $video, $device), self::ENDINGS['failed']);
        $this->ended(PublicId::fromString($newestFirst[1]), self::ENDINGS['queued']);
        $second = $this->answer($member, '?list=undelivered&limit=2&cursor=' . $first['meta']['nextCursor']);
        $third = $this->answer($member, '?list=undelivered&limit=2&cursor=' . $second['meta']['nextCursor']);

        $pages = [$first, $second, $third];
        self::assertSame(array_chunk($newestFirst, 2), array_map(static fn (array $page): array => array_column($page['data'], 'id'), $pages));
        self::assertSame([$newestFirst[1], $newestFirst[3], null], array_map(static fn (array $page): ?string => $page['meta']['nextCursor'], $pages));
        self::assertCount(11, $this->answer($member, '')['data'], 'Without a limit the list is whole.');
        self::assertCount(4, $this->answer($member, '?cursor=' . $newestFirst[2])['data'], 'A cursor without a limit answers the rest.');
    }

    #[TestWith(['list=ended'])]
    #[TestWith(['list[]=kept'])]
    #[TestWith(['limit=0'])]
    #[TestWith(['limit=101'])]
    #[TestWith(['limit=many'])]
    #[TestWith(['cursor=last'])]
    #[TestWith(['device[]=x'])]
    public function testAParameterOfAnotherFormIsRefused(string $query): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . '?' . $query, $this->createTestUser()), 400);
    }

    public function testACursorTellsNothingOfAnotherMembersDownload(): void
    {
        $library = $this->library();
        $other = $this->viewer($library);
        $theirs = $this->download($other, $this->video($library), $this->device($other))->toString();
        $member = $this->viewer($library);

        $refusals = [];
        foreach ([$theirs, strrev($theirs)] as $cursor) {
            $response = $this->authenticatedRequest('GET', self::URI . '?cursor=' . $cursor, $member);
            $refusals[] = $this->assertJsonResponse($response, 422);
        }

        self::assertSame($refusals[0], $refusals[1]);
    }

    /** @return array{data: list<array<string, mixed>>, meta: array{nextCursor: ?string, undelivered: int}} */
    private function answer(User $member, string $query): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $query, $member), 200, 'data');
    }

    /** Puts the download into a state and answers its ID. */
    private function ended(PublicId $download, string $assignments): string
    {
        $id = $download->toString();
        $this->entityManager->getConnection()->executeStatement('UPDATE offline_downloads SET ' . $assignments . ' WHERE public_id = ?', [$id]);

        return $id;
    }
}
