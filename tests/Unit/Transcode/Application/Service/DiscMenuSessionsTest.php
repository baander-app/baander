<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\Service;

use App\Catalog\Application\Port\DiscTitleSource;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Tests\Fixtures\Catalog\InMemoryDiscTitleVideoLookup;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\PlaybackAccessInterface;
use App\Transcode\Application\Port\TranscodePublicViewInterface;
use App\Transcode\Application\Service\DiscMenuSessions;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiscMenuSessionsTest extends TestCase
{
    #[DataProvider('formats')]
    public function testADiscOfEitherFormatOpensItsMenuWhereTheServerEncodesVideo(DiscFormat $format): void
    {
        $video = new PublicId();
        $store = $this->createMock(DiscMenuSessionStoreInterface::class);
        $store->expects(self::once())->method('open')->willReturnCallback(
            static fn (Uuid $session, Uuid $owner, Uuid $client, PublicId $opened): DiscMenuSessionView => new DiscMenuSessionView(
                $session,
                $owner,
                $client,
                $opened,
                DiscMenuStatus::Preparing,
                0,
                new DiscMenuState(),
            ),
        );

        $view = $this->sessions($store, $video, $format, new DeploymentProfile())->open(Uuid::v7(), Uuid::v7(), $video);

        self::assertTrue($view->videoPublicId->equals($video));
    }

    /** @return iterable<string, array{DiscFormat}> */
    public static function formats(): iterable
    {
        yield 'DVD' => [DiscFormat::Dvd];
        yield 'Blu-ray' => [DiscFormat::Bluray];
    }

    public function testARemuxServerRefusesAMenuBeforeOpeningASession(): void
    {
        $video = new PublicId();
        $store = $this->createMock(DiscMenuSessionStoreInterface::class);
        $store->expects(self::never())->method('open');

        try {
            $this->sessions($store, $video, DiscFormat::Dvd, new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2))
                ->open(Uuid::v7(), Uuid::v7(), $video);
            self::fail('A remux server opened a disc menu.');
        } catch (ConflictException $refused) {
            self::assertSame('disc_menu_unsupported', $refused->details['reason'] ?? null);
        }
    }

    private function sessions(DiscMenuSessionStoreInterface $store, PublicId $video, DiscFormat $format, DeploymentProfile $profile): DiscMenuSessions
    {
        $titles = new InMemoryDiscTitleVideoLookup();
        $titles->add(new DiscTitleSource(
            Uuid::v7(),
            Uuid::v7(),
            'Film',
            '/media/library/Film',
            $format,
            $format === DiscFormat::Dvd ? 'dvd:title:1' : 'bluray:playlist:00800',
            1,
            $video,
            [0.0],
        ));
        $publicView = $this->createStub(TranscodePublicViewInterface::class);
        $publicView->method('videoId')->willReturn(Uuid::v7());

        return new DiscMenuSessions(
            $store,
            $this->createStub(DiscMenuFilesInterface::class),
            $titles,
            $this->createStub(PlaybackAccessInterface::class),
            $publicView,
            new MediaExecutionPolicy($profile),
        );
    }
}
