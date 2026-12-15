<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\QualityTier;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A party's members encode under a server-wide number of slots per party. One member playback holds
 * one slot whatever number of quality tiers it encodes, and a playback leaves its slot when the
 * party moves on from its item; music and direct play hold none.
 */
final class PartyTranscodeSlotTest extends TestCase
{
    use PartyFixtures;
    use PartyCatalogFixtures;
    use PartyPlayableMedia;

    protected function tearDown(): void
    {
        $this->removePlayableMedia();
        parent::tearDown();
    }

    public function testWithTwoSlotsAThirdMembersEncodeIsRefusedAndTheFirstTwoKeepStreaming(): void
    {
        $this->setServerSettings(['party.max_transcode_slots' => 2]);
        [$video, $party, [$first, $second, $third]] = $this->watchParty(3);
        $sessions = [$this->startUnderParty($first, $video, $party), $this->startUnderParty($second, $video, $party)];

        $refusal = $this->refusalOf(fn (): TranscodeSession => $this->startUnderParty($third, $video, $party));

        self::assertSame(PartyRefusal::NoStreamFree, $refusal);
        self::assertSame(0, $this->sessionCount($third));
        foreach ($sessions as $session) {
            self::assertNotSame('cancelled', $this->sessionState($session));
            self::assertSame(404, $this->segmentStatus($session), 'The grant still admits the segment fetch; no segment exists yet.');
        }
    }

    public function testAnAutomaticStartOfA1080pSourceAdmitsEveryTierAndHoldsOneSlot(): void
    {
        $this->setServerSettings(['party.max_transcode_slots' => 2]);
        [$video, $party, [$first, $second, $third]] = $this->watchParty(3, height: 1080);
        $request = Uuid::generate()->toString();

        $tiers = array_map(
            fn (QualityTier $tier): TranscodeSession => $this->startUnderParty($first, $video, $party, $tier, $request),
            [QualityTier::p360(), QualityTier::p720(), QualityTier::p1080()],
        );
        $this->startUnderParty($second, $video, $party);
        $refusal = $this->refusalOf(fn (): TranscodeSession => $this->startUnderParty($third, $video, $party));

        $distinct = array_map(static fn (TranscodeSession $session): string => $session->getId()->toString(), $tiers) |> array_unique(...);
        self::assertCount(3, $distinct);
        self::assertSame(3, $this->sessionCount($first));
        self::assertSame(PartyRefusal::NoStreamFree, $refusal, 'The first member\'s three tiers and the second member\'s start fill the two slots.');
    }

    public function testAPartyAtItsLimitMovesToTheNextEpisodeWithEveryMemberEncodingAgain(): void
    {
        $this->setServerSettings(['party.max_transcode_slots' => 2]);
        [$shows, $season] = $this->season(episodes: 2);
        $host = $this->viewer($shows);
        $party = $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI, $host, [
            'kind' => 'watch_party',
            'item' => self::reference($season[0]['episode']),
        ]), 201, 'data')['data']['publicId'];
        $members = [$this->createTestUser(), $this->createTestUser()];
        foreach ($members as $member) {
            $this->invite($host, $member, $party);
            $this->join($member, $party);
        }
        $finished = array_map(fn (User $member): TranscodeSession => $this->startUnderParty($member, $season[0]['video'], $party), $members);

        $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/commands', $host, [
            'requestId' => Uuid::generate()->toString(),
            'action' => 'skip',
        ]), 200);
        $next = array_map(fn (User $member): TranscodeSession => $this->startUnderParty($member, $season[1]['video'], $party), $members);

        self::assertSame(['cancelled', 'cancelled'], array_map($this->sessionState(...), $finished), 'The move ends the finished episode\'s playbacks.');
        self::assertCount(2, $next);
    }

    public function testDisablingAMemberWhoHoldsTheOnlySlotEndsTheirEncodeAndAdmitsAnotherMembersStart(): void
    {
        $this->setServerSettings(['party.max_transcode_slots' => 1]);
        [$video, $party, [$disabled, $waiting]] = $this->watchParty(2);
        $held = $this->startUnderParty($disabled, $video, $party);
        $refusedWhileHeld = $this->refusalOf(fn (): TranscodeSession => $this->startUnderParty($waiting, $video, $party));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DisableUserCommand($disabled->getPublicId()->toString()));
        $admitted = $this->startUnderParty($waiting, $video, $party);

        self::assertSame(PartyRefusal::NoStreamFree, $refusedWhileHeld);
        self::assertSame('cancelled', $this->sessionState($held), 'The disable ends the disabled member\'s encode.');
        self::assertNotSame('cancelled', $this->sessionState($admitted));
    }

    public function testDisablingOneMemberLeavesAnotherMembersEncodeRunning(): void
    {
        $this->setServerSettings(['party.max_transcode_slots' => 2]);
        [$video, $party, [$disabled, $staying]] = $this->watchParty(2);
        $ended = $this->startUnderParty($disabled, $video, $party);
        $running = $this->startUnderParty($staying, $video, $party);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DisableUserCommand($disabled->getPublicId()->toString()));

        self::assertSame('cancelled', $this->sessionState($ended));
        self::assertNotSame('cancelled', $this->sessionState($running), 'The disable ends only the disabled member\'s encode.');
        self::assertSame(404, $this->segmentStatus($running), 'The grant still admits the staying member\'s segment fetch; no segment exists yet.');
    }

    public function testAJamWithFiveMembersUsesNoSlots(): void
    {
        $this->setServerSettings(['party.max_transcode_slots' => 1]);
        $music = $this->mediaLibrary('music');
        [, [$song]] = $this->playableAlbum($music, ['Opening']);
        $host = $this->viewer($music);
        $party = $this->createJam($host, $song);
        $members = [$host];
        for ($guest = 0; $guest < 4; ++$guest) {
            $members[] = $member = $this->createTestUser();
            $this->invite($host, $member, $party);
            $this->join($member, $party);
        }
        $stream = '/api/stream/track?' . http_build_query(['id' => $song->getPublicId()->toString(), 'party' => $party]);
        $delivery = ['kind' => 'track', 'id' => $song->getPublicId()->toString(), 'containers' => ['flac'], 'audioCodecs' => ['flac'], 'party' => $party];

        foreach ($members as $member) {
            self::assertSame(200, $this->authenticatedRequest('GET', $stream, $member)->getStatusCode());
            self::assertSame('original', $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/stream/delivery', $member, $delivery), 200, 'kind')['kind']);
        }

        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT count(*) FROM transcode_sessions s JOIN party_sessions p ON p.id = s.party_id WHERE p.public_id = :party',
            ['party' => $party],
        ));
    }

    /**
     * A watch party of a playable video whose members cannot see its library.
     *
     * @return array{VideoEntity, string, list<User>} the video, the party and its members
     */
    private function watchParty(int $members, int $height = 720): array
    {
        $movies = $this->mediaLibrary('movie');
        $video = $this->playableVideo($movies, $height);
        $host = $this->viewer($movies);
        $party = $this->createParty($host, $video);
        $joined = [];
        for ($index = 0; $index < $members; ++$index) {
            $joined[] = $member = $this->createTestUser();
            $this->invite($host, $member, $party);
            $this->join($member, $party);
        }

        return [$video, $party, $joined];
    }

    /** @param callable(): TranscodeSession $start */
    private function refusalOf(callable $start): ?PartyRefusal
    {
        try {
            $start();
        } catch (\Throwable $failure) {
            $cause = HandlerFailure::cause($failure);
            self::assertInstanceOf(PartyRefusedException::class, $cause, (string) $cause);

            return $cause->refusal;
        }

        return null;
    }

    private function sessionCount(User $user): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT count(*) FROM transcode_sessions WHERE user_id = :user',
            ['user' => $user->getId()->toString()],
        );
    }

    private function segmentStatus(TranscodeSession $session): int
    {
        $this->client->request('GET', $this->signed('/api/transcode/' . $this->jobPublicId($session) . '/tracks/video/segment.m4s', ['index' => 0, 'generation' => 1]));

        return $this->client->getResponse()->getStatusCode();
    }

    /** @param array<string, scalar> $settings */
    private function setServerSettings(array $settings): void
    {
        $response = $this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => $settings]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }
}
