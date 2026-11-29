<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Tests\Functional\TestCase;
use App\Shared\Domain\Model\PublicId;
use App\UserPreference\Application\DTO\SubtitleSelectionView;
use App\UserPreference\Application\Port\SubtitlePreferencesPortInterface;

final class SubtitlePreferencesControllerTest extends TestCase
{
    public function testReadUsesAuthenticatedOwnerAndReturnsRememberedAndEffectiveSelections(): void
    {
        $user = $this->createTestUser();
        $episode = new PublicId();
        $video = new PublicId();
        $choice = ['mode' => 'track', 'language' => 'en', 'forced' => false, 'sdh' => true, 'title' => 'English SDH'];
        $preferences = $this->createMock(SubtitlePreferencesPortInterface::class);
        $preferences->expects(self::once())->method('read')->with($user->getId(), $episode, $video)
            ->willReturn(new SubtitleSelectionView(3, $choice, 's17', 'series_substitute'));
        self::getContainer()->set(SubtitlePreferencesPortInterface::class, $preferences);
        $response = $this->authenticatedRequest('GET', '/api/user/subtitle-preferences?episodeId=' . $episode . '&videoId=' . $video . '&userId=ignored', $user);
        $data = $this->assertJsonResponse($response, 200, 'data')['data'];
        self::assertSame($choice, $data['choice']);
        self::assertSame('s17', $data['effectiveTrackKey']);
        self::assertSame(3, $data['version']);
        self::assertSame('series_substitute', $data['source']);
    }

    public function testExplicitOffUsesTheSelectedVideoAndExpectedVersion(): void
    {
        $user = $this->createTestUser();
        $episode = new PublicId();
        $video = new PublicId();
        $choice = ['mode' => 'off', 'language' => null, 'forced' => null, 'sdh' => null, 'title' => null];
        $preferences = $this->createMock(SubtitlePreferencesPortInterface::class);
        $preferences->expects(self::once())->method('save')->with($user->getId(), $episode, $video, null, 3)
            ->willReturn(new SubtitleSelectionView(4, $choice, null, 'series'));
        self::getContainer()->set(SubtitlePreferencesPortInterface::class, $preferences);
        $response = $this->authenticatedRequest('PUT', '/api/user/subtitle-preferences/series?episodeId=' . $episode . '&videoId=' . $video, $user, ['trackKey' => null, 'expectedVersion' => 3]);
        $data = $this->assertJsonResponse($response, 200, 'data')['data'];
        self::assertSame('off', $data['choice']['mode']);
        self::assertNull($data['effectiveTrackKey']);
        self::assertSame(4, $data['version']);
    }

    public function testRequiresAnAuthenticatedMember(): void
    {
        self::assertSame(401, $this->anonymousRequest('GET', '/api/user/subtitle-preferences?videoId=0123456789abABCD_-xyz')->getStatusCode());
    }

    public function testRejectsMissingVideoAndEpisodeIdentifiers(): void
    {
        $user = $this->createTestUser();
        self::assertSame(422, $this->authenticatedRequest('GET', '/api/user/subtitle-preferences', $user)->getStatusCode());
        self::assertSame(422, $this->authenticatedRequest('PUT', '/api/user/subtitle-preferences/series?videoId=0123456789abABCD_-xyz', $user, ['trackKey' => null, 'expectedVersion' => 0])->getStatusCode());
    }

    public function testAccountLanguageAndForcedOnlyAreAvailableWithoutChangingLocale(): void
    {
        $user = $this->createTestUser();
        $response = $this->authenticatedRequest('PUT', '/api/user/settings/video.subtitle_language', $user, ['value' => 'eng-GB']);
        self::assertSame('en-gb', $this->assertJsonResponse($response, 200, 'data')['data']['value']);
        $response = $this->authenticatedRequest('PUT', '/api/user/settings/video.subtitle_forced_only', $user, ['value' => true]);
        self::assertTrue($this->assertJsonResponse($response, 200, 'data')['data']['value']);
        $response = $this->authenticatedRequest('PUT', '/api/user/settings/video.subtitle_language', $user, ['value' => '../en']);
        self::assertSame(422, $response->getStatusCode());
    }
}
