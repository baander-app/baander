<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Application\Port\CurrentUserAuthorityReader;
use App\Auth\Application\Port\GuestAccountsInterface;
use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\Service\DownloadEligibility;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\Auth\SetsUpGuests;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A member downloads only what their own libraries hold, decided as playback without a party
 * decides it, over the stored grants, accounts and catalog.
 */
final class DownloadEligibilityTest extends TestCase
{
    use PartyFixtures;
    use SetsUpGuests;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testADiscTitleWhoseBackupIsNoLongerObservedIsRefusedAsPlaybackRefusesIt(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        [$title, $backup] = $this->discTitle($library);

        $whileObserved = $this->eligibility()->refusal($member->getId(), $title);
        $this->connection->update('library_disc_backups', ['observed_present' => false], ['id' => $backup->toString()], ['observed_present' => Types::BOOLEAN]);
        $afterItWentMissing = $this->eligibility()->refusal($member->getId(), $title);

        self::assertNull($whileObserved);
        self::assertSame(DownloadRefusal::MediaUnavailable, $afterItWentMissing);
    }

    public function testANewMemberMayDownloadWhatTheirLibrariesHoldAndNothingElse(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $held = $this->video($library);
        $elsewhere = $this->video($this->library());

        self::assertNull($this->eligibility()->refusal($member->getId(), $held->getPublicId()));
        self::assertSame(DownloadRefusal::MediaUnavailable, $this->eligibility()->refusal($member->getId(), $elsewhere->getPublicId()));
    }

    public function testOnlyASuperAdminTurnsAMembersDownloadsOffAndTheNextQuestionIsRefused(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $member = $this->viewer($library);
        $permission = '/api/admin/users/' . $member->getPublicId()->toString() . '/settings/download.allowed';

        $byAdmin = $this->authenticatedRequest('PUT', $permission, $this->createAdminUser(), ['value' => false]);
        $afterAdmin = $this->eligibility()->refusal($member->getId(), $video->getPublicId());
        $bySuperAdmin = $this->authenticatedRequest('PUT', $permission, $this->createSuperAdminUser(), ['value' => false]);

        self::assertSame(403, $byAdmin->getStatusCode());
        self::assertNull($afterAdmin);
        self::assertFalse($this->assertJsonResponse($bySuperAdmin, 200, 'data')['data']['value']);
        self::assertSame(DownloadRefusal::DownloadsDisabled, $this->eligibility()->refusal($member->getId(), $video->getPublicId()));
    }

    public function testAGuestWithALibraryGrantIsRefused(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $guest = $this->createGuest(GuestAccountExpiry::Never, [$library->getSlug()])->user;

        // The guest plays the video; only downloading it is refused.
        self::getContainer()->get(PlaybackMediaAccessInterface::class)->assertVideoAccess($guest->getId(), $video->getPublicId());
        self::assertSame(DownloadRefusal::GuestAccount, $this->eligibility()->refusal($guest->getId(), $video->getPublicId()));
    }

    public function testADisabledAccountIsRefused(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $member = $this->viewer($library);
        $whileEnabled = $this->eligibility()->refusal($member->getId(), $video->getPublicId());

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DisableUserCommand($member->getPublicId()->toString()));

        self::assertNull($whileEnabled);
        self::assertSame(DownloadRefusal::AccountDisabled, $this->eligibility()->refusal($member->getId(), $video->getPublicId()));
    }

    public function testAPartyMemberWhoReachesTheVideoOnlyThroughThePartyIsRefusedUntilTheyHaveTheirOwnAccess(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $host = $this->viewer($library);
        $party = $this->createParty($host, $video);
        $member = $this->createTestUser();
        $this->invite($host, $member, $party);
        $this->join($member, $party);

        $throughTheParty = $this->eligibility()->refusal($member->getId(), $video->getPublicId());
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $library->getId());
        $withOwnAccess = $this->eligibility()->refusal($member->getId(), $video->getPublicId());

        self::assertSame(DownloadRefusal::MediaUnavailable, $throughTheParty);
        self::assertNull($withOwnAccess);
    }

    /** The container removes the service while nothing uses it, so the test builds it from the services it reads. */
    private function eligibility(): DownloadEligibility
    {
        $container = self::getContainer();

        return new DownloadEligibility(
            $container->get(CurrentUserAuthorityReader::class),
            $container->get(GuestAccountsInterface::class),
            $container->get(UserSettingsContractInterface::class),
            $container->get(PlaybackMediaAccessInterface::class),
            $container->get(VideoPortInterface::class),
        );
    }

    /**
     * A title of a DVD backup the library's scan observed, with no movie or placement linking it.
     *
     * @return array{PublicId, Uuid} the title's video and the backup
     */
    private function discTitle(LibraryEntity $library): array
    {
        $video = new VideoEntity(new PublicId(), $library->getPath() . '/Backup/VIDEO_TS', bin2hex(random_bytes(16)));
        $this->entityManager->persist($video);
        $this->entityManager->flush();
        $backup = Uuid::v7();
        $this->connection->insert('library_disc_backups', [
            'id' => $backup->toString(),
            'library_id' => $library->getId()->toString(),
            'relative_path' => 'Backup',
            'candidate_kind' => 'dvd_folder',
            'observed_present' => true,
        ], ['observed_present' => Types::BOOLEAN]);
        $this->connection->insert('video_disc_titles', [
            'video_id' => $video->getId()->toString(),
            'disc_backup_id' => $backup->toString(),
            'title_key' => 'dvd:title:1',
            'source_revision' => str_repeat('a', 16),
        ]);

        return [$video->getPublicId(), $backup];
    }
}
