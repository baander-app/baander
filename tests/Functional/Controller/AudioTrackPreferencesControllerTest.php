<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\TestCase;
use App\UserPreference\Application\DTO\AudioSelectionView;
use App\UserPreference\Application\Port\AudioTrackPreferencesPortInterface;

final class AudioTrackPreferencesControllerTest extends TestCase
{
    public function testReadUsesAuthenticatedOwnerAndReturnsRememberedAndEffectiveSelections(): void
    {
        $user = $this->createTestUser();
        $episode = new PublicId();
        $video = new PublicId();
        $choice = ['language' => 'da', 'channels' => 6, 'commentary' => false];
        $preferences = $this->createMock(AudioTrackPreferencesPortInterface::class);
        $preferences->expects(self::once())->method('read')->with($user->getId(), $episode, $video)
            ->willReturn(new AudioSelectionView(3, $choice, 'a2', 'series'));
        self::getContainer()->set(AudioTrackPreferencesPortInterface::class, $preferences);
        $response = $this->authenticatedRequest('GET', '/api/user/audio-track-preferences?episodeId=' . $episode . '&videoId=' . $video . '&userId=ignored', $user);
        $data = $this->assertJsonResponse($response, 200, 'data')['data'];
        self::assertSame($choice, $data['choice']);
        self::assertSame('a2', $data['effectiveTrackKey']);
        self::assertSame(3, $data['version']);
        self::assertSame('series', $data['source']);
    }

    public function testSaveUsesTheSelectedVideoAndExpectedVersion(): void
    {
        $user = $this->createTestUser();
        $episode = new PublicId();
        $video = new PublicId();
        $choice = ['language' => 'da', 'channels' => 6, 'commentary' => false];
        $preferences = $this->createMock(AudioTrackPreferencesPortInterface::class);
        $preferences->expects(self::once())->method('save')->with($user->getId(), $episode, $video, 'a2', 3)
            ->willReturn(new AudioSelectionView(4, $choice, 'a2', 'series'));
        self::getContainer()->set(AudioTrackPreferencesPortInterface::class, $preferences);
        $response = $this->authenticatedRequest('PUT', '/api/user/audio-track-preferences/series?episodeId=' . $episode . '&videoId=' . $video, $user, ['trackKey' => 'a2', 'expectedVersion' => 3]);
        $data = $this->assertJsonResponse($response, 200, 'data')['data'];
        self::assertSame($choice, $data['choice']);
        self::assertSame('a2', $data['effectiveTrackKey']);
        self::assertSame(4, $data['version']);
    }

    public function testResetRestoresSourceDefault(): void
    {
        $user = $this->createTestUser();
        $episode = new PublicId();
        $video = new PublicId();
        $preferences = $this->createMock(AudioTrackPreferencesPortInterface::class);
        $preferences->expects(self::once())->method('reset')->with($user->getId(), $episode, $video, 4)
            ->willReturn(new AudioSelectionView(5, null, 'a1', 'source'));
        self::getContainer()->set(AudioTrackPreferencesPortInterface::class, $preferences);
        $response = $this->authenticatedRequest('DELETE', '/api/user/audio-track-preferences/series?episodeId=' . $episode . '&videoId=' . $video, $user, ['expectedVersion' => 4]);
        $data = $this->assertJsonResponse($response, 200, 'data')['data'];
        self::assertNull($data['choice']);
        self::assertSame('a1', $data['effectiveTrackKey']);
        self::assertSame('source', $data['source']);
        self::assertSame(5, $data['version']);
    }

    public function testRequiresAnAuthenticatedMember(): void
    {
        self::assertSame(401, $this->anonymousRequest('GET', '/api/user/audio-track-preferences?videoId=0123456789abABCD_-xyz')->getStatusCode());
    }

    public function testRejectsMissingVideoAndEpisodeIdentifiers(): void
    {
        $user = $this->createTestUser();
        self::assertSame(422, $this->authenticatedRequest('GET', '/api/user/audio-track-preferences', $user)->getStatusCode());
        self::assertSame(422, $this->authenticatedRequest('PUT', '/api/user/audio-track-preferences/series?videoId=0123456789abABCD_-xyz', $user, ['trackKey' => 'a1', 'expectedVersion' => 0])->getStatusCode());
    }

    public function testRejectsMissingTrackKey(): void
    {
        $user = $this->createTestUser();
        $response = $this->authenticatedRequest('PUT', '/api/user/audio-track-preferences/series?episodeId=0123456789abABCD_-xyz&videoId=0123456789abABCD_-xyz', $user, ['expectedVersion' => 0]);
        self::assertSame(422, $response->getStatusCode());
    }

    public function testDelegatedTokenNeedsPreferencesScope(): void
    {
        $user = $this->createTestUser();
        $video = new PublicId();
        $preferences = $this->createMock(AudioTrackPreferencesPortInterface::class);
        $preferences->expects(self::once())->method('read')->with($user->getId(), null, $video)
            ->willReturn(new AudioSelectionView(0, null, 'a1', 'source'));
        self::getContainer()->set(AudioTrackPreferencesPortInterface::class, $preferences);
        $refused = $this->delegatedRequest('GET', '/api/user/audio-track-preferences?videoId=' . $video, $user, ['library']);
        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertSame('insufficient_scope', json_decode((string) $refused->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']['code']);
        $allowed = $this->delegatedRequest('GET', '/api/user/audio-track-preferences?videoId=' . $video, $user, ['preferences']);
        self::assertSame(200, $allowed->getStatusCode(), (string) $allowed->getContent());
    }
}
