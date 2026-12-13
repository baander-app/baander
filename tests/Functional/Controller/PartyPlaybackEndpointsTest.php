<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;

/**
 * The party timeline over HTTP. The party plays a video without a catalogue length; its host
 * created it, and one member was invited and joined. Neither has started anything, so the
 * timeline stands stopped at the start of its first item.
 */
final class PartyPlaybackEndpointsTest extends TestCase
{
    use PartyFixtures;

    private User $host;
    private User $member;
    private string $party;

    protected function setUp(): void
    {
        parent::setUp();

        $library = $this->library();
        $this->host = $this->viewer($library);
        $this->member = $this->viewer($library);
        $this->party = $this->createParty($this->host, $this->video($library));
        $this->invite($this->host, $this->member, $this->party);
        $this->join($this->member, $this->party);
    }

    public function testAStartWaitsForThePlayersToLoadAndTheItemPlaysOnceEveryFollowingMemberHas(): void
    {
        $started = $this->command($this->host, 'start');

        self::assertSame('stopped', $started['party']['playbackState']);
        self::assertSame('item_start', $started['party']['stateDeadlineKind']);
        $item = $started['party']['currentItem']['publicId'];
        self::assertIsString($item);

        $this->report($this->host, ['deviceId' => 'host-tv', 'itemId' => $item, 'health' => 'in_sync', 'loaded' => true]);
        $party = $this->report($this->member, ['deviceId' => 'member-phone', 'itemId' => $item, 'health' => 'in_sync', 'loaded' => true]);

        self::assertSame('playing', $party['playbackState']);
        self::assertNull($party['stateDeadlineKind']);
        self::assertSame($party['anchorAt'], $party['serverTime'], 'The item started at the instant the last player loaded it.');
        self::assertSame([true, true], array_column($party['members'], 'loaded'));
    }

    public function testAMemberWithoutAStreamShowsSoOnTheirRowToEveryMemberUntilTheirPlayerReportsAgain(): void
    {
        $item = $this->command($this->host, 'start')['party']['currentItem']['publicId'];

        $this->report($this->member, ['deviceId' => 'member-phone', 'itemId' => $item, 'health' => 'no_stream']);

        self::assertSame('no_stream', $this->syncHealth($this->party($this->host), $this->member));
        self::assertSame('no_stream', $this->syncHealth($this->party($this->member), $this->member));

        $this->report($this->member, ['deviceId' => 'member-phone', 'itemId' => $item, 'health' => 'in_sync']);

        self::assertSame('in_sync', $this->syncHealth($this->party($this->host), $this->member));
        self::assertSame('in_sync', $this->syncHealth($this->party($this->member), $this->member));
    }

    public function testACommandSentAgainWithItsRequestIdAnswersWithItsRevisionAndChangesNothing(): void
    {
        $requestId = '0193b3c4-1d2e-7f00-8a00-0000000000a1';
        $first = $this->command($this->host, 'start', $requestId);
        $later = $this->command($this->host, 'set_shared_control', enabled: true);

        $again = $this->command($this->host, 'start', $requestId);

        self::assertSame($first['revision'], $again['revision']);
        self::assertSame($requestId, $again['requestId']);
        self::assertSame($later['party']['revision'], $again['party']['revision'], 'The replay advanced nothing.');
        self::assertTrue($again['party']['controlShared']);
        self::assertGreaterThan($first['revision'], $later['revision']);
    }

    public function testAPauseFromAMemberWithoutControlStepsThemOutAndTheyReturn(): void
    {
        $paused = $this->command($this->member, 'pause');

        self::assertSame('stepped_out', $this->memberState($paused['party'], $this->member));
        self::assertSame('stopped', $paused['party']['playbackState'], 'The party is not paused.');

        $returned = $this->steer('/return', $this->member, ['requestId' => '0193b3c4-1d2e-7f00-8a00-0000000000b2']);

        self::assertSame('following', $this->memberState($returned['party'], $this->member));
    }

    public function testWithSharedControlAMembersCommandSteersTheParty(): void
    {
        $this->command($this->host, 'set_shared_control', enabled: true);

        $started = $this->command($this->member, 'start');

        self::assertSame('item_start', $started['party']['stateDeadlineKind']);
        self::assertSame('following', $this->memberState($started['party'], $this->member));
    }

    public function testASkipFromAMemberWithoutControlIsForbiddenAndChangesNothing(): void
    {
        $before = $this->party($this->host);

        $response = $this->authenticatedRequest('POST', $this->uri('/commands'), $this->member, [
            'requestId' => '0193b3c4-1d2e-7f00-8a00-0000000000c3',
            'action' => 'skip',
        ]);

        $this->assertJsonResponse($response, 403, 'error');
        self::assertSame($before['revision'], $this->party($this->host)['revision']);
    }

    public function testACommandToAnEndedPartyIsRefusedWithTheEndedCode(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $this->uri(''), $this->host), 200);

        $response = $this->authenticatedRequest('POST', $this->uri('/commands'), $this->member, [
            'requestId' => '0193b3c4-1d2e-7f00-8a00-0000000000d4',
            'action' => 'pause',
        ]);

        $refused = $this->assertJsonResponse($response, 409, 'error')['error'];
        self::assertSame(['reason' => 'party_ended'], $refused['details']);
    }

    public function testAnUnknownActionOrAMalformedRequestIdIsAValidationError(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri('/commands'), $this->host, [
            'requestId' => '0193b3c4-1d2e-7f00-8a00-0000000000e5',
            'action' => 'rewind',
        ]), 422);
        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri('/commands'), $this->host, [
            'requestId' => 'not-a-uuid',
            'action' => 'pause',
        ]), 422);
        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri('/commands'), $this->host, [
            'requestId' => '0193b3c4-1d2e-7f00-8a00-0000000000e6',
            'action' => 'seek',
        ]), 422);
    }

    public function testTheClockSampleIsAnInstantWithMilliseconds(): void
    {
        $this->assertJsonResponse($this->anonymousRequest('GET', '/api/party/time'), 401);

        $sample = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/party/time', $this->member), 200, 'data')['data'];

        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/', $sample['serverTime']);
    }

    /** @return array<string, mixed> the command's answer: its request ID, the revision it produced, and the party */
    private function command(User $user, string $action, ?string $requestId = null, ?bool $enabled = null): array
    {
        $body = ['requestId' => $requestId ?? $this->requestId(), 'action' => $action];
        if ($enabled !== null) {
            $body['enabled'] = $enabled;
        }

        return $this->steer('/commands', $user, $body);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function steer(string $path, User $user, array $body): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri($path), $user, $body), 200, 'data')['data'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed> the party after the report
     */
    private function report(User $user, array $body): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri('/reports'), $user, $body), 200, 'data')['data'];
    }

    /** @return array<string, mixed> */
    private function party(User $user): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $this->uri(''), $user), 200, 'data')['data'];
    }

    /** @param array<string, mixed> $party */
    private function memberState(array $party, User $user): string
    {
        return array_column($party['members'], 'state', 'userId')[$user->getPublicId()->toString()];
    }

    /** @param array<string, mixed> $party */
    private function syncHealth(array $party, User $user): ?string
    {
        return array_column($party['members'], 'syncHealth', 'userId')[$user->getPublicId()->toString()];
    }

    private function uri(string $path): string
    {
        return self::PARTY_SESSIONS_URI . $this->party . $path;
    }

    private function requestId(): string
    {
        return Uuid::v4()->toString();
    }
}
