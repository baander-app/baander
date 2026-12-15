<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Infrastructure;

use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Port\LibraryMediaFileRefusedException;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Infrastructure\DiscFolderWalkMemo;
use App\Library\Infrastructure\LibraryDiscBackups;
use App\Library\Infrastructure\Scanner\DiscFolderMembers;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class LibraryDiscBackupsTest extends TestCase
{
    private string $root;
    private string $outside;
    private string $libraryPath;
    private MockClock $clock;
    private LibraryRepositoryInterface $libraries;
    private LibraryDiscBackups $backups;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/baander-disc-paths-' . bin2hex(random_bytes(6));
        $this->root = $base . '/library';
        $this->outside = $base . '/outside';
        $filesystem = new Filesystem();
        $filesystem->mkdir([
            $this->root . '/Heat (1995)/VIDEO_TS',
            $this->root . '/Ronin (1998)/BDMV',
            $this->outside . '/BDMV',
        ]);
        $filesystem->dumpFile($this->root . '/Heat (1995)/Heat.iso', 'disc image');
        $filesystem->dumpFile($this->outside . '/private.m2ts', 'another library');
        $filesystem->symlink($this->outside . '/BDMV', $this->root . '/Escaped/BDMV');
        $this->libraryPath = $this->root;
        $this->libraries = $this->createStub(LibraryRepositoryInterface::class);
        $this->libraries->method('findByUuid')->willReturnCallback(fn (): Library => Library::create(
            'Movies',
            new LibrarySlug('movies'),
            new LibraryPath($this->libraryPath),
            LibraryType::Movie,
            FilesystemType::Local,
        ));
        $this->clock = new MockClock('2026-12-15 12:00:00');
        $this->backups = $this->backupsWithEntryLimit(DiscFolderMembers::ENTRY_LIMIT);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove(dirname($this->root));
    }

    public function testDiscReadersOpenTheImageTheVideoTsFolderOrTheFolderHoldingBdmv(): void
    {
        $root = (string) realpath($this->root);

        $iso = $this->backups->resolve($this->backup('Heat (1995)/Heat.iso', DiscCandidateKind::IsoImage));
        $dvd = $this->backups->resolve($this->backup('Heat (1995)/VIDEO_TS', DiscCandidateKind::DvdFolder));
        $bluray = $this->backups->resolve($this->backup('Ronin (1998)/BDMV', DiscCandidateKind::BlurayFolder));

        self::assertSame([$root . '/Heat (1995)/Heat.iso', $root . '/Heat (1995)/Heat.iso'], [$iso->backupPath, $iso->inputPath]);
        self::assertSame([$root . '/Heat (1995)/VIDEO_TS', $root . '/Heat (1995)/VIDEO_TS'], [$dvd->backupPath, $dvd->inputPath]);
        self::assertSame([$root . '/Ronin (1998)/BDMV', $root . '/Ronin (1998)'], [$bluray->backupPath, $bluray->inputPath]);
    }

    public function testABackupCarriesTheCanonicalLibraryRootAndItsPathBeneathIt(): void
    {
        $root = (string) realpath($this->root);

        $iso = $this->backups->resolve($this->backup('Heat (1995)/Heat.iso', DiscCandidateKind::IsoImage));
        $bluray = $this->backups->resolve($this->backup('Ronin (1998)/BDMV', DiscCandidateKind::BlurayFolder));

        self::assertSame([$root, 'Heat (1995)/Heat.iso'], [$iso->libraryRoot, $iso->relativePath]);
        self::assertSame([$root, 'Ronin (1998)/BDMV'], [$bluray->libraryRoot, $bluray->relativePath]);
    }

    public function testABackupThatIsTheLibraryRootIsTheRootItself(): void
    {
        $this->libraryPath = $this->root . '/Heat (1995)/VIDEO_TS';

        $dvd = $this->backups->resolve($this->backup('.', DiscCandidateKind::DvdFolder));

        self::assertSame([(string) realpath($this->libraryPath), '.'], [$dvd->libraryRoot, $dvd->relativePath]);
    }

    public function testALibraryRootReachedThroughALinkResolvesToItsTarget(): void
    {
        $this->libraryPath = dirname($this->root) . '/linked-library';
        new Filesystem()->symlink($this->root, $this->libraryPath);

        $iso = $this->backups->resolve($this->backup('Heat (1995)/Heat.iso', DiscCandidateKind::IsoImage));

        self::assertSame([(string) realpath($this->root), 'Heat (1995)/Heat.iso'], [$iso->libraryRoot, $iso->relativePath]);
    }

    public function testAFolderLinkedInsideTheLibraryGivesThePathTheBackupResolvesTo(): void
    {
        new Filesystem()->symlink($this->root . '/Heat (1995)', $this->root . '/Heat');

        $iso = $this->backups->resolve($this->backup('Heat/Heat.iso', DiscCandidateKind::IsoImage));

        self::assertSame([(string) realpath($this->root), 'Heat (1995)/Heat.iso'], [$iso->libraryRoot, $iso->relativePath]);
    }

    public function testABlurayFolderAtTheLibraryRootIsRefusedBecauseItsDiscRootLiesOutside(): void
    {
        $this->expectException(LibraryMediaFileRefusedException::class);
        $this->backups->resolve($this->backup('.', DiscCandidateKind::BlurayFolder));
    }

    public function testALinkLeavingTheLibraryIsRefused(): void
    {
        $this->expectException(LibraryMediaFileRefusedException::class);
        $this->backups->resolve($this->backup('Escaped/BDMV', DiscCandidateKind::BlurayFolder));
    }

    /** @return iterable<string, array{string, string, DiscCandidateKind}> */
    public static function membersLeadingOutside(): iterable
    {
        yield 'DVD title stream' => ['Heat (1995)/VIDEO_TS', 'VTS_01_2.VOB', DiscCandidateKind::DvdFolder];
        yield 'Blu-ray clip' => ['Ronin (1998)/BDMV', 'STREAM/00002.m2ts', DiscCandidateKind::BlurayFolder];
    }

    #[DataProvider('membersLeadingOutside')]
    public function testAFolderBackupWithAMemberLeadingOutsideTheLibraryIsRefused(
        string $relativePath,
        string $member,
        DiscCandidateKind $kind,
    ): void {
        $this->linkOutside($relativePath . '/' . $member);

        $this->expectException(LibraryMediaFileRefusedException::class);
        $this->backups->resolve($this->backup($relativePath, $kind));
    }

    public function testLinksThatStayInsideAFolderBackupResolve(): void
    {
        $root = (string) realpath($this->root);
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->root . '/Heat (1995)/VIDEO_TS/VTS_01_1.VOB', 'title stream');
        $filesystem->symlink('VTS_01_1.VOB', $this->root . '/Heat (1995)/VIDEO_TS/VTS_01_2.VOB');
        $filesystem->dumpFile($this->root . '/Ronin (1998)/BDMV/STREAM/00001.m2ts', 'clip');
        $filesystem->symlink('00001.m2ts', $this->root . '/Ronin (1998)/BDMV/STREAM/00002.m2ts');

        $dvd = $this->backups->resolve($this->backup('Heat (1995)/VIDEO_TS', DiscCandidateKind::DvdFolder));
        $bluray = $this->backups->resolve($this->backup('Ronin (1998)/BDMV', DiscCandidateKind::BlurayFolder));

        self::assertSame($root . '/Heat (1995)/VIDEO_TS', $dvd->inputPath);
        self::assertSame($root . '/Ronin (1998)', $bluray->inputPath);
    }

    /**
     * @return iterable<string, array{string, DiscCandidateKind, list<string>, string}> the backup, its kind, members
     *     that make four entries with the directories they create, and the member past the limit
     */
    public static function treesAtTheEntryLimit(): iterable
    {
        yield 'DVD with a nested directory' => ['Heat (1995)/VIDEO_TS', DiscCandidateKind::DvdFolder, ['VIDEO_TS.IFO', 'VTS_01_0.IFO', 'EXTRA/notes.txt'], 'VTS_01_1.VOB'];
        yield 'Blu-ray with its certificate tree' => ['Ronin (1998)/BDMV', DiscCandidateKind::BlurayFolder, ['index.bdmv', 'STREAM/00001.m2ts', '../CERTIFICATE/id.bdmv'], 'STREAM/00002.m2ts'];
    }

    /** @param list<string> $members */
    #[DataProvider('treesAtTheEntryLimit')]
    public function testAFolderBackupPastTheEntryLimitIsRefusedWithItsOwnMessage(
        string $relativePath,
        DiscCandidateKind $kind,
        array $members,
        string $pastTheLimit,
    ): void {
        $filesystem = new Filesystem();
        foreach ($members as $member) {
            $filesystem->dumpFile($this->root . '/' . $relativePath . '/' . $member, 'member');
        }
        $backups = $this->backupsWithEntryLimit(4);
        $backup = $this->backup($relativePath, $kind);

        $atTheLimit = $backups->resolve($backup);
        $filesystem->dumpFile($this->root . '/' . $relativePath . '/' . $pastTheLimit, 'member');
        $this->clock->sleep(60);

        self::assertSame((string) realpath($this->root . '/' . $relativePath), $atTheLimit->backupPath);
        $this->expectExceptionObject(new LibraryMediaFileRefusedException('A disc backup holds more than 4 entries.'));
        $backups->resolve($backup);
    }

    public function testAMemberLeavingTheBackupKeepsItsOwnMessage(): void
    {
        $this->linkOutside('Heat (1995)/VIDEO_TS/VTS_01_1.VOB');

        $this->expectExceptionObject(new LibraryMediaFileRefusedException('A disc backup member lies outside the backup.'));
        $this->backups->resolve($this->backup('Heat (1995)/VIDEO_TS', DiscCandidateKind::DvdFolder));
    }

    public function testABackupOfAnotherKindIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->backups->resolve($this->backup('Heat (1995)/Heat.iso', DiscCandidateKind::DvdFolder));
    }

    public function testALookupWithinAMinuteOfTheWalkReusesItsVerdict(): void
    {
        $ronin = $this->backup('Ronin (1998)/BDMV', DiscCandidateKind::BlurayFolder);
        $this->backups->resolve($ronin);
        $this->linkOutside('Ronin (1998)/BDMV/STREAM/00002.m2ts');

        $this->clock->sleep(59);
        $withinTheMinute = $this->outcome($ronin);
        $this->clock->sleep(1);

        self::assertSame(['resolved', 'refused'], [$withinTheMinute, $this->outcome($ronin)]);
    }

    public function testARefusalIsReusedWithinTheMinuteToo(): void
    {
        $heat = $this->backup('Heat (1995)/VIDEO_TS', DiscCandidateKind::DvdFolder);
        $this->linkOutside('Heat (1995)/VIDEO_TS/VTS_01_2.VOB');

        $first = $this->outcome($heat);
        new Filesystem()->remove($this->root . '/Heat (1995)/VIDEO_TS/VTS_01_2.VOB');
        $this->clock->sleep(59);
        $withinTheMinute = $this->outcome($heat);
        $this->clock->sleep(1);

        self::assertSame(['refused', 'refused', 'resolved'], [$first, $withinTheMinute, $this->outcome($heat)]);
    }

    public function testAnotherKindOfTheSameFolderIsWalkedAgain(): void
    {
        $this->backups->resolve($this->backup('Ronin (1998)/BDMV', DiscCandidateKind::DvdFolder));
        $this->linkOutside('Ronin (1998)/CERTIFICATE');

        $this->expectException(LibraryMediaFileRefusedException::class);
        $this->backups->resolve($this->backup('Ronin (1998)/BDMV', DiscCandidateKind::BlurayFolder));
    }

    public function testAnotherFolderIsWalkedOnItsOwn(): void
    {
        new Filesystem()->mkdir($this->root . '/Thief (1981)/VIDEO_TS');
        $this->linkOutside('Thief (1981)/VIDEO_TS/VTS_01_1.VOB');
        $this->backups->resolve($this->backup('Heat (1995)/VIDEO_TS', DiscCandidateKind::DvdFolder));

        $this->expectException(LibraryMediaFileRefusedException::class);
        $this->backups->resolve($this->backup('Thief (1981)/VIDEO_TS', DiscCandidateKind::DvdFolder));
    }

    public function testTheSameFolderUnderAnotherLibraryRootIsWalkedAgain(): void
    {
        $this->backups->resolve($this->backup('Ronin (1998)/BDMV', DiscCandidateKind::BlurayFolder));
        $this->linkOutside('Ronin (1998)/BDMV/STREAM/00002.m2ts');
        $this->libraryPath = dirname($this->root);

        $this->expectException(LibraryMediaFileRefusedException::class);
        $this->backups->resolve($this->backup('library/Ronin (1998)/BDMV', DiscCandidateKind::BlurayFolder));
    }

    public function testAVerdictIsNotReusedAfterTheClockStepsBack(): void
    {
        $ronin = $this->backup('Ronin (1998)/BDMV', DiscCandidateKind::BlurayFolder);
        $this->backups->resolve($ronin);
        $this->linkOutside('Ronin (1998)/BDMV/STREAM/00002.m2ts');
        $this->clock->modify('-1 hour');

        $this->expectException(LibraryMediaFileRefusedException::class);
        $this->backups->resolve($ronin);
    }

    public function testARemovedBackupIsNotFoundWithinTheMinute(): void
    {
        $heat = $this->backup('Heat (1995)/VIDEO_TS', DiscCandidateKind::DvdFolder);
        $this->backups->resolve($heat);
        new Filesystem()->remove($this->root . '/Heat (1995)/VIDEO_TS');

        $this->expectExceptionObject(new InvalidArgumentException('Disc backup not found.'));
        $this->backups->resolve($heat);
    }

    public function testALibraryPathEditIsSeenWithinTheMinute(): void
    {
        $ronin = $this->backup('Ronin (1998)/BDMV', DiscCandidateKind::BlurayFolder);
        $this->backups->resolve($ronin);
        $this->libraryPath = $this->outside;

        $this->expectExceptionObject(new InvalidArgumentException('Disc backup not found.'));
        $this->backups->resolve($ronin);
    }

    private function outcome(DiscBackupObserved $backup): string
    {
        try {
            $this->backups->resolve($backup);

            return 'resolved';
        } catch (LibraryMediaFileRefusedException) {
            return 'refused';
        }
    }

    private function backupsWithEntryLimit(int $entryLimit): LibraryDiscBackups
    {
        return new LibraryDiscBackups(
            $this->createStub(EntityManagerInterface::class),
            $this->libraries,
            new DiscFolderWalkMemo($this->clock, $entryLimit),
        );
    }

    private function linkOutside(string $member): void
    {
        new Filesystem()->symlink($this->outside . '/private.m2ts', $this->root . '/' . $member);
    }

    private function backup(string $relativePath, DiscCandidateKind $kind): DiscBackupObserved
    {
        return new DiscBackupObserved(new Uuid(), new Uuid(), $relativePath, $kind, true, [
            'format' => $kind === DiscCandidateKind::BlurayFolder ? 'bluray' : 'dvd',
            'titles' => [],
        ]);
    }
}
