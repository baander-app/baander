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
use App\Library\Infrastructure\LibraryDiscBackups;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class LibraryDiscBackupsTest extends TestCase
{
    private string $root;
    private string $outside;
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
        $filesystem->symlink($this->outside . '/BDMV', $this->root . '/Escaped/BDMV');
        $libraries = $this->createStub(LibraryRepositoryInterface::class);
        $libraries->method('findByUuid')->willReturn(Library::create(
            'Movies',
            new LibrarySlug('movies'),
            new LibraryPath($this->root),
            LibraryType::Movie,
            FilesystemType::Local,
        ));
        $this->backups = new LibraryDiscBackups($this->createStub(EntityManagerInterface::class), $libraries);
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
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->outside . '/private.m2ts', 'another library');
        $filesystem->symlink($this->outside . '/private.m2ts', $this->root . '/' . $relativePath . '/' . $member);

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

    public function testABackupOfAnotherKindIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->backups->resolve($this->backup('Heat (1995)/Heat.iso', DiscCandidateKind::DvdFolder));
    }

    private function backup(string $relativePath, DiscCandidateKind $kind): DiscBackupObserved
    {
        return new DiscBackupObserved(new Uuid(), new Uuid(), $relativePath, $kind, true, [
            'format' => $kind === DiscCandidateKind::BlurayFolder ? 'bluray' : 'dvd',
            'titles' => [],
        ]);
    }
}
