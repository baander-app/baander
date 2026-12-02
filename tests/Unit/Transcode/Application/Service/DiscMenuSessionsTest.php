<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\Service;

use App\Catalog\Application\Port\DiscTitleSource;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Tests\Fixtures\Catalog\InMemoryDiscTitleVideoLookup;
use App\Tests\Unit\Transcode\FreeTranscodeSessionShare;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\DTO\HeldTranscodeSession;
use App\Transcode\Application\Exception\TranscodeSessionLimitException;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\PlaybackAccessInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodePublicViewInterface;
use App\Transcode\Application\Port\TranscodeSessionSharePort;
use App\Transcode\Application\Service\DiscMenuSessions;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiscMenuSessionsTest extends TestCase
{
    use FreeTranscodeSessionShare;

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

    public function testAnOpenLocksInATranscodeStartsOrderInsideOneTransaction(): void
    {
        $video = new PublicId();
        $calls = [];
        $inTransaction = false;
        $share = $this->createStub(TranscodeSessionSharePort::class);
        $share->method('lockUser')->willReturnCallback(static function () use (&$calls, &$inTransaction): void {
            $calls[] = ['member lock', $inTransaction];
        });
        $share->method('heldBy')->willReturnCallback(static function () use (&$calls, &$inTransaction): array {
            $calls[] = ['sessions read', $inTransaction];

            return [];
        });
        $ownership = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $ownership->method('lockAdmission')->willReturnCallback(static function () use (&$calls, &$inTransaction): void {
            $calls[] = ['video lock', $inTransaction];
        });
        $store = $this->createStub(DiscMenuSessionStoreInterface::class);
        $store->method('open')->willReturnCallback(static function (Uuid $session, Uuid $owner, Uuid $client, PublicId $opened) use (&$calls, &$inTransaction): DiscMenuSessionView {
            $calls[] = ['insert', $inTransaction];

            return new DiscMenuSessionView($session, $owner, $client, $opened, DiscMenuStatus::Preparing, 0, new DiscMenuState());
        });
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(static function (callable $operation) use (&$inTransaction): mixed {
            $inTransaction = true;
            try {
                return $operation();
            } finally {
                $inTransaction = false;
            }
        });

        $this->sessions($store, $video, DiscFormat::Dvd, new DeploymentProfile(), $share, $ownership, $transaction)->open(Uuid::v7(), Uuid::v7(), $video);

        self::assertSame([['member lock', true], ['video lock', true], ['sessions read', true], ['insert', true]], $calls);
    }

    public function testAMemberWhoseVideoSessionsAreAllInUseIsRefusedBeforeASessionOpens(): void
    {
        $video = new PublicId();
        $store = $this->createMock(DiscMenuSessionStoreInterface::class);
        $store->expects(self::never())->method('open');
        $menusInUse = array_map(
            static fn (int $index): HeldTranscodeSession => HeldTranscodeSession::discMenu(Uuid::v7(), Uuid::v7(), 'player-' . $index, new \DateTimeImmutable(), true),
            range(1, 6),
        );
        $share = $this->createStub(TranscodeSessionSharePort::class);
        $share->method('heldBy')->willReturn($menusInUse);

        try {
            $this->sessions($store, $video, DiscFormat::Dvd, new DeploymentProfile(), $share)->open(Uuid::v7(), Uuid::v7(), $video);
            self::fail('A seventh video session opened.');
        } catch (TranscodeSessionLimitException $refused) {
            self::assertSame(['reason' => 'transcode_session_limit', 'limit' => 6], $refused->details);
        }
    }

    private function sessions(
        DiscMenuSessionStoreInterface $store,
        PublicId $video,
        DiscFormat $format,
        DeploymentProfile $profile,
        ?TranscodeSessionSharePort $share = null,
        ?TranscodeExecutionOwnershipPort $ownership = null,
        ?TransactionPortInterface $transaction = null,
    ): DiscMenuSessions {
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
        if ($transaction === null) {
            $transaction = $this->createStub(TransactionPortInterface::class);
            $transaction->method('run')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        }

        return new DiscMenuSessions(
            $store,
            $this->createStub(DiscMenuFilesInterface::class),
            $titles,
            $this->createStub(PlaybackAccessInterface::class),
            $publicView,
            new MediaExecutionPolicy($profile),
            $this->freeSessionShare($share),
            $ownership ?? $this->createStub(TranscodeExecutionOwnershipPort::class),
            $transaction,
        );
    }
}
