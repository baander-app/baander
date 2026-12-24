<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure\Doctrine\Query;

use App\Activity\Application\DTO\VideoResumeState;
use App\Activity\Application\DTO\ViewingState;
use App\Activity\Application\Port\ViewingStatePortInterface;
use App\Catalog\Infrastructure\Doctrine\Query\VideoViewingProjection;
use App\Catalog\Infrastructure\Doctrine\Query\VideoWorkAvailability;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type FileLink from VideoWorkAvailability
 */
final class VideoViewingProjectionTest extends TestCase
{
    private const array PLAYABLE_FILE = ['kind' => 'file', 'format' => null, 'name' => null, 'menu' => false, 'playable' => true, 'unavailableReason' => null];

    /** @return iterable<string, array{DeploymentProfile}> */
    public static function deploymentsWithoutVideoEncoding(): iterable
    {
        yield 'remux deployment' => [new DeploymentProfile('remux', sharedCopySlots: 2)];
        yield 'transcode deployment without video slots' => [new DeploymentProfile(videoEncoderSlots: 0)];
    }

    public function testADiscTitlePlaysAndOffersItsMenuWhereTheServerEncodesVideo(): void
    {
        $title = $this->projection(new DeploymentProfile())->title(
            [$this->link('dvd:title:2'), $this->link('bluray:playlist:00800', 'Heat (1995)/Heat Blu-ray/BDMV'), $this->link(null)],
            new ViewingState([], [], []),
            false,
        );

        self::assertSame(
            [
                ['kind' => 'disc', 'format' => 'dvd', 'name' => 'Heat', 'menu' => true, 'playable' => true, 'unavailableReason' => null],
                ['kind' => 'disc', 'format' => 'bluray', 'name' => 'Heat Blu-ray', 'menu' => true, 'playable' => true, 'unavailableReason' => null],
                self::PLAYABLE_FILE,
            ],
            array_column($title['videos'], 'source'),
        );
    }

    #[DataProvider('deploymentsWithoutVideoEncoding')]
    public function testADiscTitleCannotPlayAndSaysWhyWhereTheServerEncodesNoVideo(DeploymentProfile $deployment): void
    {
        $title = $this->projection($deployment)->title(
            [$this->link('dvd:title:2'), $this->link('bluray:playlist:00800', 'Heat (1995)/Heat Blu-ray/BDMV'), $this->link(null)],
            new ViewingState([], [], []),
            false,
        );

        self::assertSame(
            [
                ['kind' => 'disc', 'format' => 'dvd', 'name' => 'Heat', 'menu' => false, 'playable' => false, 'unavailableReason' => 'disc_title_requires_encoding'],
                ['kind' => 'disc', 'format' => 'bluray', 'name' => 'Heat Blu-ray', 'menu' => false, 'playable' => false, 'unavailableReason' => 'disc_title_requires_encoding'],
                self::PLAYABLE_FILE,
            ],
            array_column($title['videos'], 'source'),
        );
    }

    #[DataProvider('deploymentsWithoutVideoEncoding')]
    public function testThePlayableFileIsTheDefaultOverADiscPlayedLaterWhereTheServerEncodesNoVideo(DeploymentProfile $deployment): void
    {
        $disc = $this->link('dvd:title:1');
        $file = $this->link(null);
        $state = $this->played([$disc, 50.0, '2026-11-30T20:00:00+00:00'], [$file, 30.0, '2026-11-28T20:00:00+00:00']);

        $title = $this->projection($deployment)->title([$disc, $file], $state, false);

        self::assertSame($file['public_id'], $title['defaultVideoPublicId']);
        self::assertSame(0.3, $title['progress']);
        self::assertCount(2, $title['videos']);
    }

    public function testTheMostRecentlyPlayedDiscStaysTheDefaultWhereTheServerEncodesVideo(): void
    {
        $disc = $this->link('dvd:title:1');
        $file = $this->link(null);
        $state = $this->played([$disc, 50.0, '2026-11-30T20:00:00+00:00'], [$file, 30.0, '2026-11-28T20:00:00+00:00']);

        $title = $this->projection(new DeploymentProfile())->title([$file, $disc], $state, false);

        self::assertSame($disc['public_id'], $title['defaultVideoPublicId']);
        self::assertSame(0.5, $title['progress']);
    }

    public function testATitleWithoutAPlayableVersionKeepsItsMostRecentlyPlayedDisc(): void
    {
        $first = $this->link('dvd:title:1');
        $second = $this->link('bluray:playlist:00001');
        $state = $this->played([$first, 20.0, '2026-11-28T20:00:00+00:00'], [$second, 40.0, '2026-11-30T20:00:00+00:00']);

        $title = $this->projection(new DeploymentProfile('remux', sharedCopySlots: 2))->title([$first, $second], $state, false);

        self::assertSame($second['public_id'], $title['defaultVideoPublicId']);
        self::assertSame(0.4, $title['progress']);
    }

    public function testDiscTitlesFollowTheFileExtrasByDiscAndTitleNumberUnderTheirBackupsName(): void
    {
        $links = [
            $this->link('dvd:title:12', 'Heat (1995)/Disc 2/VIDEO_TS', 'other'),
            $this->link(null, 'Heat (1995)/Trailer.mkv', 'trailer'),
            $this->link('dvd:title:3', 'Heat (1995)/HEAT - Disc 1.ISO', 'other'),
            $this->link('dvd:title:9', 'Heat (1995)/Disc 2/VIDEO_TS', 'other'),
            $this->link(null, 'Heat (1995)/Feature.mkv'),
            $this->link(null, 'Heat (1995)/Teaser.mkv', 'trailer'),
            $this->link('bluray:playlist:00800', 'Heat (1995)/BDMV', 'other'),
        ];

        $extras = $this->projection(new DeploymentProfile())->extras($links, new ViewingState([], [], []));

        self::assertSame([
            [$links[1]['placement_public_id'], null],
            [$links[5]['placement_public_id'], null],
            [$links[3]['placement_public_id'], ['name' => 'Disc 2', 'format' => 'dvd', 'title' => 9]],
            [$links[0]['placement_public_id'], ['name' => 'Disc 2', 'format' => 'dvd', 'title' => 12]],
            [$links[2]['placement_public_id'], ['name' => 'HEAT - Disc 1', 'format' => 'dvd', 'title' => 3]],
            [$links[6]['placement_public_id'], ['name' => 'Heat (1995)', 'format' => 'bluray', 'title' => 800]],
        ], array_map(static fn (array $extra): array => [$extra['placementPublicId'], $extra['disc']], $extras));
    }

    #[DataProvider('deploymentsWithoutVideoEncoding')]
    public function testADiscTitleIsNoExtraWhereTheServerEncodesNoVideo(DeploymentProfile $deployment): void
    {
        $trailer = $this->link(null, 'Heat (1995)/Trailer.mkv', 'trailer');

        $extras = $this->projection($deployment)->extras(
            [$this->link('dvd:title:3', 'Heat (1995)/Heat.iso', 'other'), $trailer],
            new ViewingState([], [], []),
        );

        self::assertSame([$trailer['placement_public_id']], array_column($extras, 'placementPublicId'));
    }

    private function projection(DeploymentProfile $deployment): VideoViewingProjection
    {
        return new VideoViewingProjection(self::createStub(ViewingStatePortInterface::class), $deployment);
    }

    /** @return FileLink */
    private function link(?string $discTitleKey, string $relativePath = 'Heat (1995)/Heat.iso', ?string $extraKind = null): array
    {
        return [
            'work_id' => Uuid::v7()->toString(),
            'library_id' => Uuid::v7()->toString(),
            'video_id' => Uuid::v7()->toString(),
            'placement_public_id' => bin2hex(random_bytes(8)),
            'relative_path' => $relativePath,
            'extra_kind' => $extraKind,
            'public_id' => bin2hex(random_bytes(8)),
            'width' => 1920,
            'height' => 1080,
            'duration' => 100,
            'video_bitrate' => null,
            'disc_title_key' => $discTitleKey,
        ];
    }

    /** @param array{FileLink, float, string} ...$plays the link, its position in seconds and when it was last played */
    private function played(array ...$plays): ViewingState
    {
        $resumes = [];
        foreach ($plays as [$link, $position, $playedAt]) {
            $resumes[$link['video_id']] = new VideoResumeState(
                Uuid::fromString($link['video_id']),
                $position,
                new \DateTimeImmutable($playedAt),
            );
        }

        return new ViewingState([], [], $resumes);
    }
}
