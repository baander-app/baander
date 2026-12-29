<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\DTO\CurrentUserAuthority;
use App\Auth\Application\Port\CurrentUserAuthorityReader;
use App\Auth\Application\Port\GuestAccountsInterface;
use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Download\Application\Command\RequestDownloadCommand;
use App\Download\Application\CommandHandler\RequestDownloadHandler;
use App\Download\Application\DTO\DownloadDevice;
use App\Download\Application\DTO\RequestedDownload;
use App\Download\Application\Port\DownloadFilesInterface;
use App\Download\Application\Port\DownloadSourcePinsInterface;
use App\Download\Application\Service\DownloadChoiceRules;
use App\Download\Application\Service\DownloadChoices;
use App\Download\Application\Service\DownloadEligibility;
use App\Download\Application\Service\DownloadIntake;
use App\Download\Application\Service\DownloadOffer;
use App\Download\Application\Service\DownloadPermission;
use App\Download\Application\Service\EstimateKeys;
use App\Download\Application\Service\OriginalChecksums;
use App\Download\Application\Service\PresetSelection;
use App\Download\Application\Service\StorageAdmission;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Download\Domain\Repository\DownloadPresetRepositoryInterface;
use App\Download\Infrastructure\Doctrine\DownloadEstimateRepository;
use App\Download\Infrastructure\Doctrine\OfflineDownloadRepository;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\OriginalPlayabilityInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\Session\Application\Port\DeviceOwnershipInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\MediaReadScope;
use App\Tests\Fixtures\Download\DownloadLockSessions;
use App\Tests\Fixtures\Download\StubDownloadStorageSpace;
use App\Tests\Fixtures\Download\StubOfflineEncode;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use App\Transcode\Application\DTO\RequestedQuality;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use App\UserPreference\Application\Port\UserSettingView;
use Closure;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\MessageBus;

/**
 * Two requests over two PostgreSQL sessions that overlap: the first has written its download and not
 * committed it, and a child process runs the second through the same production handler. The storage
 * limit is 1 GiB and each member's limit is one download at once, so each pair fits only one.
 */
final class DownloadRequestLockTest extends TestCase
{
    use DownloadLockSessions;

    /** 2.2 times it is most of 1 GiB. */
    private const int MOST_OF_THE_STORAGE = 400_000_000;

    public function testTwoMembersRequestsCannotTogetherPassTheStorageLimit(): void
    {
        $first = $this->user();
        $second = $this->user();

        $wait = $this->overlap($first, $second, self::MOST_OF_THE_STORAGE, $outcome);

        self::assertSame(['done' => true], $outcome);
        self::assertSame('advisory', $wait['waitsOn']);
        self::assertSame(['slot'], $this->reasons($first['id']));
        self::assertSame(['storage'], $this->reasons($second['id']), 'The second request sees the first one\'s reservation.');
    }

    public function testAMembersTwoRequestsCannotTogetherPassTheirLimitOfDownloadsAtOnce(): void
    {
        $member = $this->user();

        // A download of the source file reserves nothing, so only the member's lock is between them.
        $wait = $this->overlap($member, $member, 0, $outcome);

        self::assertSame(['done' => false], $outcome, 'The second request is refused.');
        self::assertSame('advisory', $wait['waitsOn']);
        self::assertCount(1, $this->reasons($member['id']));
    }

    /**
     * Requests a download for the member under a limit of one at once.
     *
     * @param int $size the target size, or 0 for the source file
     * @param (Closure(): void)|null $beforeCommit runs once the download is written
     * @return bool false when the member is at their limit
     */
    public static function request(EntityManager $manager, Uuid $member, PublicId $device, int $size, ?Closure $beforeCommit = null): bool
    {
        $selection = $size === 0 ? DownloadSelection::original() : DownloadSelection::converted('source', 'h264', RateMode::Size, $size, [1]);
        $capabilities = new DownloadDevice(containers: ['mp4'], videoCodecs: ['h264'], audioCodecs: ['aac']);
        try {
            $requested = self::handler($manager, $beforeCommit)(new RequestDownloadCommand($member, new PublicId(), $device, $capabilities, $selection, Uuid::v4()->toString()));
        } catch (ConflictException) {
            return false;
        }
        self::assertInstanceOf(RequestedDownload::class, $requested);

        return $requested->created;
    }

    /**
     * Runs the first request up to its commit, starts the second one in the child and commits once
     * the child waits.
     *
     * @param array{id: Uuid, email: string, device: PublicId} $first
     * @param array{id: Uuid, email: string, device: PublicId} $second
     * @param array<string, mixed>|null $outcome the second request's
     * @param-out array<string, mixed> $outcome
     * @return array{pid: int, waitsOn: string}
     */
    private function overlap(array $first, array $second, int $size, ?array &$outcome): array
    {
        $child = null;
        $wait = null;
        self::assertTrue(self::request($this->manager, $first['id'], $first['device'], $size, function () use ($second, $size, &$child, &$wait): void {
            $child = $this->start('request', $second['id']->toString(), $second['device']->toString(), (string) $size);
            $wait = BlockedLockWait::await($this->observer, $child, $this->workerPid);
        }));
        self::assertIsArray($child);
        self::assertIsArray($wait);
        $outcome = $this->finish($child);

        return $wait;
    }

    /** @return list<?string> why each of the member's committed downloads waits */
    private function reasons(Uuid $member): array
    {
        return $this->observer->fetchFirstColumn('SELECT reason FROM ' . $this->schema . '.offline_downloads WHERE user_id = ?', [$member->toString()]);
    }

    /** The production handler over the session's own tables, with a video every member has and settings that hold one download. */
    private static function handler(EntityManager $manager, ?Closure $beforeCommit): RequestDownloadHandler
    {
        $downloads = new OfflineDownloadRepository($manager);
        $encode = new StubOfflineEncode();
        $settings = self::createStub(UserSettingsContractInterface::class);
        $settings->method('setting')->willReturnCallback(static function (string $user, string $key): UserSettingView {
            $value = [DownloadSettingDefinitions::ALLOWED => true, DownloadSettingDefinitions::MAX_ACTIVE => 1, DownloadSettingDefinitions::MAX_QUALITY => DownloadSettingDefinitions::MAX_QUALITY_UNLIMITED][$key];

            return new UserSettingView($key, $key, 'string', [], false, $value, true, $value, true, 'user');
        });
        $system = self::createConfiguredStub(SystemSettingsPortInterface::class, ['get' => 1]);
        $videos = self::createConfiguredStub(VideoPortInterface::class, ['getSourceMetadata' => new VideoSourceMetadata(
            Uuid::v7(),
            new PublicId()->toString(),
            '/media/film.mp4',
            'film.mp4',
            4096,
            'video/mp4',
            'hash',
            'mov,mp4,m4a,3gp,3g2,mj2',
            'h264',
            0,
            [['streamIndex' => 1, 'codec' => 'aac', 'channels' => 2]],
            1920,
            1080,
            24.0,
            1500.0,
        )]);
        $scopes = self::createConfiguredStub(MediaReadScopeProviderInterface::class, ['forUser' => MediaReadScope::authenticated(Uuid::v4(), LibraryReadScope::unrestricted())]);
        $offer = new DownloadOffer(
            new DownloadChoices(
                new DownloadEligibility(
                    new DownloadPermission(
                        self::createConfiguredStub(CurrentUserAuthorityReader::class, ['read' => new CurrentUserAuthority(['ROLE_USER'], disabled: false)]),
                        self::createStub(GuestAccountsInterface::class),
                        $settings,
                    ),
                    self::createStub(PlaybackMediaAccessInterface::class),
                    $videos,
                ),
                $scopes,
                $videos,
                self::createStub(VideoSubtitleInventoryPort::class),
                self::createConfiguredStub(OriginalPlayabilityInterface::class, ['playsOriginal' => true]),
                $encode,
                self::createConfiguredStub(AllowedQualityTiersPortInterface::class, ['qualifiedTierNames' => RequestedQuality::TIERS]),
                $settings,
                $system,
                new DownloadChoiceRules(),
            ),
            $scopes,
            $videos,
            self::createConfiguredStub(DownloadSourcePinsInterface::class, ['pin' => new SourcePin('hash', 4096, 1_765_000_000)]),
        );
        $admission = new StorageAdmission($downloads, $system, new StubDownloadStorageSpace(), self::createStub(DownloadFilesInterface::class), PartyCreationRace::transaction($manager, null));

        return new RequestDownloadHandler(
            $downloads,
            self::createStub(DownloadPresetRepositoryInterface::class),
            self::createConfiguredStub(DeviceOwnershipInterface::class, ['ownsDevice' => true]),
            $offer,
            new PresetSelection(),
            new DownloadIntake($downloads, $admission, new EstimateKeys($encode), new DownloadEstimateRepository($manager), $settings, new OriginalChecksums(new MessageBus(), $downloads)),
            $admission,
            PartyCreationRace::transaction($manager, $beforeCommit),
        );
    }
}
