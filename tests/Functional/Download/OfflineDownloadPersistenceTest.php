<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\DownloadPreset;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\DownloadState;
use App\Download\Domain\Model\EstimateRequest;
use App\Download\Domain\Model\EstimateState;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Model\PresetChoices;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Download\Infrastructure\Doctrine\DownloadPresetRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Downloads, estimates and presets as the migrated schema and their repositories keep them: what
 * their member's and device's foreign keys allow and remove, how a lease fences a preparing
 * download, and what disabling the member does to them.
 */
final class OfflineDownloadPersistenceTest extends TestCase
{
    private Connection $connection;
    private OfflineDownloadRepositoryInterface $downloads;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->downloads = self::getContainer()->get(OfflineDownloadRepositoryInterface::class);
    }

    public function testAMembersSecondDownloadUnderOneRequestIdIsRefusedWhileAnotherMembersIsStored(): void
    {
        $member = $this->createTestUser();
        $other = $this->createTestUser();
        $this->download($member, $this->device($member), 'tablet-request-1');
        $this->download($other, $this->device($other), 'tablet-request-1');
        $device = $this->device($member);
        $video = $this->video();

        try {
            $this->download($member, $device, 'tablet-request-1', $video);
            self::fail('The member\'s second download under the request ID is stored.');
        } catch (UniqueConstraintViolationException $refused) {
            self::assertStringContainsString('uniq_offline_downloads_user_id_request_id', $refused->getMessage());
        }

        self::assertSame(['tablet-request-1'], $this->column('request_id', $member));
        self::assertSame(['tablet-request-1'], $this->column('request_id', $other));
    }

    public function testADownloadToAnotherMembersDeviceIsRefused(): void
    {
        $member = $this->createTestUser();
        $theirDevice = $this->device($this->createTestUser());

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->download($member, $theirDevice, 'borrowed-device');
    }

    public function testForgettingADeviceRemovesItsDownloadsAndPresetsAndKeepsTheOtherDevices(): void
    {
        $member = $this->createTestUser();
        $phone = $this->device($member);
        $laptop = $this->device($member);
        $this->download($member, $phone, 'phone-request');
        $this->download($member, $laptop, 'laptop-request');
        $this->preset($member, $phone);
        $this->preset($member, $laptop);

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/devices/' . $phone->toString(), $member), 200);

        self::assertSame([$laptop->toString()], $this->column('device_public_id', $member));
        self::assertSame([$laptop->toString()], $this->connection->fetchFirstColumn('SELECT device_public_id FROM download_presets WHERE user_id = ?', [$member->getId()->toString()]));
    }

    public function testDeletingTheSourceKeepsAPreparedFileForItsOwner(): void
    {
        $member = $this->createTestUser();
        $video = $this->video();
        $download = $this->download($member, $this->device($member), 'prepared', $video);
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'ready', reason = NULL, file_bytes = 4096 WHERE id = ?", [$download->getId()->toString()]);

        $this->connection->executeStatement('DELETE FROM videos WHERE id = ?', [$video->getId()->toString()]);

        $kept = $this->downloads->findByPublicId($download->getPublicId());
        self::assertNotNull($kept);
        self::assertSame(DownloadState::Ready, $kept->getDownloadState());
        self::assertNull($kept->getVideoId());
    }

    public function testALapsedLeaseIsClaimedUnderTheNextGenerationAndItsOldHolderIsFencedOut(): void
    {
        $member = $this->createTestUser();
        $download = $this->download($member, $this->device($member), 'lease');
        $first = $this->downloads->claim($download->getId(), 'media-child-1', 60);
        self::assertNotNull($first);
        self::assertTrue($this->downloads->recordProgress($first, PreparationStage::Video, 40));

        $whileHeld = $this->downloads->claim($download->getId(), 'media-child-2', 60);
        $this->connection->executeStatement("UPDATE offline_downloads SET lease_expires_at = CURRENT_TIMESTAMP - interval '1 second' WHERE id = ?", [$download->getId()->toString()]);
        $second = $this->downloads->claim($download->getId(), 'media-child-2', 60);

        self::assertNull($whileHeld);
        self::assertNotNull($second);
        self::assertSame([1, 2], [$first->generation, $second->generation]);
        self::assertFalse($this->downloads->recordProgress($first, PreparationStage::Finishing, 90), 'The old holder writes no progress.');
        self::assertFalse($this->downloads->renew($first, 60), 'The old holder renews no lease.');
        $resumed = $this->downloads->findByPublicId($download->getPublicId());
        self::assertSame([DownloadState::Preparing, PreparationStage::Video, 40], [$resumed?->getDownloadState(), $resumed?->getStage(), $resumed?->getProgressPercent()]);
        self::assertTrue($this->downloads->recordProgress($second, PreparationStage::Finishing, 90));
    }

    public function testDisablingAMemberCancelsTheirWorkAndReleasesTheirPreparedFiles(): void
    {
        $member = $this->createTestUser();
        $device = $this->device($member);
        $queued = $this->download($member, $device, 'queued');
        $preparing = $this->download($member, $device, 'preparing');
        $lease = $this->downloads->claim($preparing->getId(), 'media-child', 60);
        self::assertNotNull($lease);
        $ready = $this->download($member, $device, 'ready');
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'ready', reason = NULL WHERE id = ?", [$ready->getId()->toString()]);
        $cancelled = $this->download($member, $device, 'cancelled');
        $cancelled->withdraw(CancellationReason::Member);
        $this->downloads->save($cancelled);
        $estimate = DownloadEstimate::request($member->getId(), $this->video()->getId(), 'sample', 'estimate', new EstimateRequest(
            new SourcePin('sha256:' . str_repeat('ab', 32), 4096, 1_765_000_000),
            DownloadSelection::converted('720p', 'h264', RateMode::Quality, 3, [1]),
            'vmaf_v1.0.16_3d0h',
        ));
        self::getContainer()->get(DownloadEstimateRepositoryInterface::class)->add($estimate);
        $other = $this->createTestUser();
        $theirs = $this->download($other, $this->device($other), 'queued');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DisableUserCommand($member->getPublicId()->toString()));

        self::assertSame([
            'queued' => ['cancelled', 'account_departed'],
            'preparing' => ['cancelled', 'account_departed'],
            'ready' => ['released', null],
            'cancelled' => ['cancelled', 'member'],
            'another member\'s' => ['queued', 'slot'],
        ], [
            'queued' => $this->stateOf($queued),
            'preparing' => $this->stateOf($preparing),
            'ready' => $this->stateOf($ready),
            'cancelled' => $this->stateOf($cancelled),
            'another member\'s' => $this->stateOf($theirs),
        ]);
        $estimateNow = self::getContainer()->get(DownloadEstimateRepositoryInterface::class)->findByPublicId($estimate->getPublicId());
        self::assertSame([EstimateState::Cancelled, CancellationReason::AccountDeparted], [$estimateNow?->getEstimateState(), $estimateNow?->getReason()]);
        self::assertFalse($this->downloads->recordProgress($lease, PreparationStage::Video, 10), 'The work child of a cancelled download writes nothing.');
    }

    private function device(User $member): PublicId
    {
        $device = new PublicId();
        $this->connection->insert('devices', [
            'id' => Uuid::v7()->toString(),
            'public_id' => $device->toString(),
            'user_id' => $member->getId()->toString(),
            'device_id' => Uuid::v4()->toString(),
            'created_at' => '2026-12-17 12:00:00+00',
        ]);

        return $device;
    }

    private function download(User $member, PublicId $device, string $requestId, ?VideoEntity $video = null): OfflineDownload
    {
        $video ??= $this->video();
        $download = OfflineDownload::request($member->getId(), $device, $video->getId(), DownloadSelection::converted('source', 'h264', RateMode::Bitrate, 4_000_000, [1]), new SourcePin('sha256:' . str_repeat('ab', 32), 4096, 1_765_000_000), $requestId);
        $this->downloads->add($download);

        return $download;
    }

    /** A video that no movie or episode places, which is all a download's foreign key needs. */
    private function video(): VideoEntity
    {
        $video = new VideoEntity(new PublicId(), '/media/download-source.mkv', bin2hex(random_bytes(16)));
        $this->entityManager->persist($video);
        $this->entityManager->flush();

        return $video;
    }

    private function preset(User $member, PublicId $device): void
    {
        $choices = new PresetChoices('1080p', 'h264', RateMode::Quality, 23, ['en'], null, false, false);
        new DownloadPresetRepository($this->entityManager)->add(DownloadPreset::create($member->getId(), $device, 'Travel', $choices, true));
    }

    /** @return list<string> the column of the member's downloads */
    private function column(string $column, User $member): array
    {
        return $this->connection->fetchFirstColumn('SELECT ' . $column . ' FROM offline_downloads WHERE user_id = ? ORDER BY ' . $column, [$member->getId()->toString()]);
    }

    /** @return array{string, ?string} the download's stored state and reason */
    private function stateOf(OfflineDownload $download): array
    {
        $row = $this->connection->fetchAssociative('SELECT state, reason FROM offline_downloads WHERE id = ?', [$download->getId()->toString()]);
        self::assertIsArray($row);

        return [$row['state'], $row['reason']];
    }
}
