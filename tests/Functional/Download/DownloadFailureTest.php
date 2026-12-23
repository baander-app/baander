<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Download\Application\Command\PurgeDownloadsCommand;
use App\Download\Application\CommandHandler\PurgeDownloadsHandler;
use App\Download\Application\Port\DownloadStorageSpaceInterface;
use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Download\Domain\Model\EstimateLease;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Tests\Fixtures\Download\KeptDownloadSlot;
use App\Tests\Fixtures\Download\StubDownloadStorageSpace;
use App\Tests\Fixtures\Download\StubOfflineEncode;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\DTO\OfflineEncodeError;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * How work that goes wrong in a media child ends its row: with a reason, without its reservation,
 * and without a second claim that would go wrong the same way for ever.
 */
final class DownloadFailureTest extends TestCase
{
    use DownloadSources;

    private const int GB = 1024 ** 3;

    /** 2.2 times it is most of a storage limit of 1 GiB. */
    private const int MOST_OF_THE_LIMIT = 400_000_000;

    private StubOfflineEncode $encode;
    private StubDownloadStorageSpace $space;
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->entityManager->getConnection();
        $this->encode = new StubOfflineEncode();
        $this->space = new StubDownloadStorageSpace();
        self::getContainer()->set(OfflineEncodeInterface::class, $this->encode);
        self::getContainer()->set(DownloadStorageSpaceInterface::class, $this->space);
    }

    /** @return iterable<string, array{Throwable, string}> the error in the encode, and the reason the download fails with */
    public static function errors(): iterable
    {
        yield 'a failure the encode names' => [new OfflineEncodeFailedException(OfflineEncodeError::TargetExceeded, 'The file stays over its target.'), 'target_exceeded'];
        yield 'an error it does not' => [new RuntimeException('No such column.'), 'encode_failed'];
        yield 'a command that ended for certain' => [new NativeExecutionException('The command was refused.', false), 'encode_failed'];
    }

    #[DataProvider('errors')]
    public function testAnErrorInTheEncodeFailsItsDownloadAndAdmitsTheOneWaitingForItsStorage(Throwable $error, string $reason): void
    {
        [$member, $failing, $waiting] = $this->oneInWorkAndOneWaiting();
        $this->encode->duringEncode = static fn () => throw $error;

        $this->work();

        self::assertSame(['failed', $reason], $this->stateAndReason($member, $failing));
        self::assertSame(['queued', 'slot'], $this->stateAndReason($member, $waiting), 'The failed download\'s reservation counts no longer.');
        self::assertSame([$this->rowId($waiting)], $this->claimable());
    }

    public function testACommandThatMayStillRunFailsItsDownloadAndReachesTheChildsExit(): void
    {
        [$member, $failing, $waiting] = $this->oneInWorkAndOneWaiting();
        $this->encode->duringEncode = static fn () => throw new NativeExecutionException('The command may still run.');

        try {
            $this->work();
            self::fail('The media worker has to learn that its slot is not free.');
        } catch (NativeExecutionException $uncertain) {
            self::assertTrue($uncertain->uncertain);
        }

        self::assertSame(['failed', 'encode_failed'], $this->stateAndReason($member, $failing));
        self::assertSame(['queued', 'slot'], $this->stateAndReason($member, $waiting));
    }

    public function testAnErrorInAMeasurementFailsItsEstimate(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $estimate = $this->estimate($member, $this->video($library));
        $this->encode->duringEstimate = static fn () => throw new RuntimeException('No such column.');

        $this->work();

        self::assertSame(['failed', 'encode_failed'], $this->estimateStateAndReason($estimate));
        self::assertSame([], $this->claimable());
        self::assertDirectoryDoesNotExist($this->storage() . '/estimates/' . $estimate);
    }

    public function testACommandThatMayStillRunFailsItsEstimateAndReachesTheChildsExit(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $estimate = $this->estimate($member, $this->video($library));
        $this->encode->duringEstimate = static fn () => throw new NativeExecutionException('The command may still run.');

        try {
            $this->work();
            self::fail('The media worker has to learn that its slot is not free.');
        } catch (NativeExecutionException) {
            self::assertSame(['failed', 'encode_failed'], $this->estimateStateAndReason($estimate));
        }
    }

    public function testADownloadThatFillsTheDiskWaitsWithItsWorkUntilTheDiskHoldsTheRest(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $download = $this->create($member, $this->video($library), $this->device($member), ['rateMode' => 'size', 'rateValue' => 10 * self::GB])['id'];
        $this->encode->duringEncode = static function (OfflineEncodeRequest $request): never {
            new Filesystem()->dumpFile($request->workDirectory . '/chunk-00000.mp4', 'a closed chunk');

            throw new OfflineEncodeFailedException(OfflineEncodeError::ServerStorageFull, 'No space left on device.');
        };

        $this->work();

        self::assertSame(['queued', 'storage'], $this->stateAndReason($member, $download));
        self::assertFileExists($this->storage() . '/' . $download . '/work/chunk-00000.mp4');
        self::assertSame([], $this->claimable(), 'Nothing claims it again on its own.');

        $this->space->free = 20 * self::GB;
        $this->purge();
        self::assertSame(['queued', 'storage'], $this->stateAndReason($member, $download), 'Of the 22 GiB reserved, next to nothing is written.');

        // A sparse file has the size of a chunk without its blocks.
        $chunk = fopen($this->storage() . '/' . $download . '/work/chunk-00001.mp4', 'wb');
        self::assertIsResource($chunk);
        ftruncate($chunk, 3 * self::GB);
        fclose($chunk);
        $this->purge();
        self::assertSame(['queued', 'slot'], $this->stateAndReason($member, $download), 'The 3 GiB its work holds are not asked of the free space again.');

        $this->encode->duringEncode = null;
        $this->work();
        self::assertSame(['ready', null], $this->stateAndReason($member, $download));
    }

    public function testAnEstimateThatFillsTheDiskFails(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $estimate = $this->estimate($member, $this->video($library));
        $this->encode->duringEstimate = static fn () => throw new OfflineEncodeFailedException(OfflineEncodeError::ServerStorageFull, 'No space left on device.');

        $this->work();

        self::assertSame(['failed', 'server_storage_full'], $this->estimateStateAndReason($estimate));
    }

    public function testADownloadWhoseChildDiedInThreeRunsInARowFailsInsteadOfBeingClaimedAgain(): void
    {
        [$member, $dying, $waiting] = $this->oneInWorkAndOneWaiting();
        for ($run = 0; $run < 3; ++$run) {
            self::assertSame([$this->rowId($dying)], $this->claimable());
            $this->die($dying, PreparationStage::Video);
        }

        $this->work();

        self::assertSame([], $this->encode->encoded);
        self::assertSame(['failed', 'encode_failed'], $this->stateAndReason($member, $dying));
        self::assertSame(['queued', 'slot'], $this->stateAndReason($member, $waiting));
    }

    public function testALaterStageAndAReleaseEndTheCountOfDeadChildren(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $device = $this->device($member);
        $advancing = $this->create($member, $this->video($library), $device)['id'];
        $this->die($advancing, PreparationStage::Audio);
        $this->die($advancing, PreparationStage::Audio);
        $this->die($advancing, PreparationStage::Video);
        $this->die($advancing, PreparationStage::Video);
        $paused = $this->create($member, $this->video($library), $device)['id'];
        $this->die($paused, PreparationStage::Video);
        $this->die($paused, PreparationStage::Video);
        $this->assign($paused, "state = 'paused', reason = 'live_playback', lease_holder = NULL, lease_expires_at = NULL");
        $this->die($paused, PreparationStage::Video);

        $this->work();

        self::assertSame(['ready', null], $this->stateAndReason($member, $advancing));
        self::assertSame(['ready', null], $this->stateAndReason($member, $paused));
    }

    public function testAnEstimateWhoseChildDiedInThreeRunsInARowFails(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $estimate = $this->estimate($member, $this->video($library));
        $estimates = self::getContainer()->get(DownloadEstimateRepositoryInterface::class);
        $id = Uuid::fromString((string) $this->connection->fetchOne('SELECT id FROM download_estimates WHERE public_id = ?', [$estimate]));
        for ($run = 0; $run < 3; ++$run) {
            self::assertInstanceOf(EstimateLease::class, $estimates->claim($id, 'media-child-' . $run, 30));
            $this->connection->executeStatement("UPDATE download_estimates SET lease_expires_at = now() - interval '1 second' WHERE id = ?", [$id->toString()]);
        }

        $this->work();

        self::assertSame([], $this->encode->measured);
        self::assertSame(['failed', 'encode_failed'], $this->estimateStateAndReason($estimate));
    }

    public function testAClaimForAMemberWhoLostTheLibraryCancelsTheDownloadWithoutEncoding(): void
    {
        [$member, $lost, $waiting] = $this->oneInWorkAndOneWaiting();
        $this->unlink((string) $this->connection->fetchOne('SELECT video_id FROM offline_downloads WHERE public_id = ?', [$lost]));

        $source = self::getContainer()->get(DownloadWorkSourceInterface::class);
        $source->run($this->rowId($lost), 'media-child', new KeptDownloadSlot(), static fn (): bool => false);

        self::assertSame([], $this->encode->encoded);
        self::assertSame(['cancelled', 'access_revoked'], $this->rowStateAndReason($lost));
        self::assertSame(['queued', 'slot'], $this->rowStateAndReason($waiting), 'The cancelled download\'s reservation counts no longer.');
    }

    public function testAVideoOrAMemberDeletedDuringItsMeasurementLeavesNoEstimateAndNoError(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $quality = ['rateMode' => 'quality', 'rateValue' => 3];
        $ofVideo = $this->create($member, $video, $this->device($member), $quality)['id'];
        $this->encode->duringEstimate = function () use ($video): void {
            $this->unlink($video->getId()->toString());
            $this->connection->executeStatement('DELETE FROM videos WHERE id = ?', [$video->getId()->toString()]);
        };
        $this->work();

        $leaver = $this->viewer($library);
        $this->create($leaver, $this->video($library), $this->device($leaver), $quality);
        $this->encode->duringEstimate = fn () => $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$leaver->getId()->toString()]);
        $this->work();

        self::assertNotSame('encode_failed', $this->rowStateAndReason($ofVideo)[1]);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM download_estimates WHERE user_id IN (?, ?)', [$member->getId()->toString(), $leaver->getId()->toString()]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM offline_downloads WHERE user_id = ?', [$leaver->getId()->toString()]));
    }

    /**
     * Two downloads of which the storage limit holds one at a time.
     *
     * @return array{User, string, string}
     */
    private function oneInWorkAndOneWaiting(): array
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $device = $this->device($member);
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => ['download.storage_limit_gb' => 1]]), 200);
        $size = ['rateMode' => 'size', 'rateValue' => self::MOST_OF_THE_LIMIT];
        $first = $this->create($member, $this->video($library), $device, $size);
        $second = $this->create($member, $this->video($library), $device, $size);
        self::assertSame(['slot', 'storage'], [$first['reason'], $second['reason']]);
        self::assertGreaterThan(self::GB / 2, OfflineDownload::reservationFor(self::MOST_OF_THE_LIMIT));

        return [$member, $first['id'], $second['id']];
    }

    private function estimate(User $member, VideoEntity $video): string
    {
        $response = $this->authenticatedRequest('POST', '/api/downloads/estimates', $member, [
            'video' => $video->getPublicId()->toString(),
            'device' => self::capabilities(),
            'selection' => ['resolution' => 'source', 'videoCodec' => 'h264', 'audioStreams' => [1], 'rateMode' => 'quality', 'rateValue' => 3],
        ]);

        return $this->assertJsonResponse($response, 202, 'data')['data']['id'];
    }

    /**
     * A child claims the download, works up to the stage and is killed, and its lease runs out. A
     * claim compares the lease with the start of the transaction, here the test's, so the lease ends
     * before now() and not before clock_timestamp().
     */
    private function die(string $download, PreparationStage $stage): void
    {
        $downloads = self::getContainer()->get(OfflineDownloadRepositoryInterface::class);
        $id = Uuid::fromString($this->rowId($download));
        $before = $downloads->findById($id)?->getStage();
        $lease = $downloads->claim($id, 'media-child', 30);
        self::assertNotNull($lease);
        self::assertTrue($downloads->recordProgress($lease, $stage, 10, $stage->comesAfter($before)));
        $this->assign($download, "lease_expires_at = now() - interval '1 second'");
    }

    /** Takes the video out of its library. */
    private function unlink(string $video): void
    {
        $this->connection->executeStatement('DELETE FROM video_placements WHERE video_id = ?', [$video]);
        $this->connection->executeStatement('DELETE FROM movie_video WHERE video_id = ?', [$video]);
    }

    private function purge(): void
    {
        self::getContainer()->get(PurgeDownloadsHandler::class)(new PurgeDownloadsCommand());
    }

    /** @return array{string, ?string} */
    private function stateAndReason(User $member, string $download): array
    {
        $shown = $this->show($member, $download);

        return [$shown['state'], $shown['reason']];
    }

    /** @return array{string, ?string} */
    private function rowStateAndReason(string $download): array
    {
        return array_values($this->connection->fetchAssociative('SELECT state, reason FROM offline_downloads WHERE public_id = ?', [$download]) ?: []);
    }

    /** @return array{string, ?string} */
    private function estimateStateAndReason(string $estimate): array
    {
        return array_values($this->connection->fetchAssociative('SELECT state, reason FROM download_estimates WHERE public_id = ?', [$estimate]) ?: []);
    }

    private function rowId(string $download): string
    {
        return (string) $this->connection->fetchOne('SELECT id FROM offline_downloads WHERE public_id = ?', [$download]);
    }

    private function storage(): string
    {
        return $_SERVER['CONVERT_STORAGE_PATH'] . '/downloads';
    }
}
