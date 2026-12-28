<?php

declare(strict_types=1);

namespace Baander\Core\Tests;

use Baander\Core\MediaFolderProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MediaFolderProbeTest extends TestCase
{
    private const string BTRFS = 'btrfs /dev/sda2 rw,seclabel,ssd,subvolid=262,subvol=/@/home';
    private const string EXT4 = 'ext4 /dev/sda1 rw,seclabel';
    private const string SELINUX = "system_u:system_r:container_t:s0:c1,c2\0";

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-media-probe-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/process/attr', 0700, true);
        mkdir($this->directory . '/media/music', 0755, true);
    }

    protected function tearDown(): void
    {
        chmod($this->directory . '/media/music', 0755);
        new Filesystem()->remove($this->directory);
    }

    private function mount(string $root, string $fileSystem = self::EXT4, string $label = 'docker-default (enforce)'): void
    {
        $target = $this->directory . '/media/music';
        file_put_contents($this->directory . '/process/mountinfo', "20 1 0:30 / / rw - overlay overlay rw\n"
            . '21 20 8:1 ' . strtr($root, [' ' => '\040', '\\' => '\134', "\n" => '\012']) . ' ' . $target . ' ro,relatime master:1 - ' . $fileSystem . "\n"
            . "22 20 0:31 / /proc rw - proc proc rw\n");
        file_put_contents($this->directory . '/process/attr/current', $label);
    }

    private function probe(int $user = 1000, int $group = 1000): MediaFolderProbe
    {
        return new MediaFolderProbe($user, [$group], $this->directory . '/media', $this->directory . '/process');
    }

    private function fill(string ...$entries): void
    {
        foreach ($entries as $entry) {
            $path = $this->directory . '/media/music/' . $entry;
            is_dir(dirname($path)) || mkdir(dirname($path), 0755, true);
            str_ends_with($entry, '/') ? mkdir($path) : touch($path);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function foldersThatAreNoLinks(): iterable
    {
        yield 'on the drive of the system' => ['/srv/Müsik & Film', '/srv/Müsik & Film', self::EXT4];
        yield 'on a drive of its own' => ['/mnt/nas/films', '/films', self::EXT4];
        yield 'a whole drive' => ['/mnt/drive', '/', self::EXT4];
        yield 'a whole network share' => ['/mnt/nas', '/', 'nfs4 nas:/export rw,vers=4.2'];
        yield 'on a Btrfs subvolume' => ['/home/anna/Music', '/@/home/anna/Music', self::BTRFS];
        yield 'a whole Btrfs subvolume with another name' => ['/mnt/media', '/@media', 'btrfs /dev/sdb rw,subvolid=258,subvol=/@media'];
        yield 'a subvolume with a space in its name' => ['/mnt/media/films', '/my media/films', 'btrfs /dev/sdb rw,subvolid=258,subvol=/my\040media'];
        yield 'a folder mounted under a new name' => ['/srv/music', '/data/audio', self::EXT4];
        yield 'the same on Fedora' => ['/srv/music', '/root/data/audio', 'btrfs /dev/sda3 rw,subvolid=256,subvol=/root'];
        yield 'the same on Btrfs' => ['/srv/music', '/@/home/anna/Audio', self::BTRFS];
        yield 'a share from its subfolder' => ['/mnt/music', '/Musik', 'cifs //nas/media rw'];
        yield 'a share from a hidden or odd subfolder' => ['/mnt/music', '/.media/etc', 'cifs //nas/media rw'];
        yield 'a guest that cannot see the host\'s path' => ['/mnt/media', '/subvol-100/audio', 'zfs tank/media rw'];
        yield 'a drive with folders named like a system\'s' => ['/mnt/disk/tmp/music', '/tmp/music', self::EXT4];
        yield 'a hidden folder that is named openly' => ['/srv/.music', '/srv/.music', self::EXT4];
        yield 'below the deployment of an image-based system' => ['/var/home/anna/Music', '/root/ostree/deploy/fedora/var/home/anna/Music', 'btrfs /dev/sda3 rw,subvolid=256,subvol=/root'];
    }

    #[DataProvider('foldersThatAreNoLinks')]
    public function testAFolderThatCanBeReadIsAccepted(string $folder, string $root, string $fileSystem): void
    {
        $this->fill('Artist/Album/1.flac', 'cover.jpg');
        $this->mount($root, $fileSystem, self::SELINUX);

        self::assertNull($this->probe()->misplaced('music', $folder));
        self::assertNull($this->probe()->problem('music', $folder));
        self::assertNull($this->probe()->contents('music', $folder));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function linksToForbiddenPlaces(): iterable
    {
        yield 'a system directory' => ['/etc', self::EXT4, '/etc belongs to the operating system.'];
        yield 'Docker\'s data' => ['/var/lib/docker/volumes/x/_data', self::EXT4, '/var/lib/docker/volumes/x/_data belongs to the operating system.'];
        yield 'a whole home' => ['/home/martin', self::EXT4, '/home/martin is a whole home'];
        yield 'a whole home on its own subvolume' => ['/@/home/martin', self::BTRFS, '/home/martin is a whole home'];
        yield 'a whole home on a subvolume with a sign in its name' => ['/@home/martin', 'btrfs /dev/sda2 rw,subvolid=257,subvol=/@home', '/home/martin is a whole home'];
        yield 'a whole home on Fedora' => ['/home/martin', 'btrfs /dev/sda3 rw,subvolid=256,subvol=/home', '/home/martin is a whole home'];
        yield 'Docker\'s data on a subvolume' => ['/@/var/lib/docker', 'btrfs /dev/sda2 rw,subvolid=258,subvol=/@/var', '/var/lib/docker belongs to the operating system.'];
        yield 'all homes' => ['/@/home', self::BTRFS, '/home holds the homes of all users.'];
        yield 'keys' => ['/home/martin/.ssh', self::EXT4, '/home/martin/.ssh is in a hidden folder of a home'];
        yield 'keys on a drive of homes' => ['/martin/.ssh', self::EXT4, '/martin/.ssh is hidden, and programs keep keys and passwords in hidden folders.'];
        yield 'out of a snapshot' => ['/@/.snapshots/1/snapshot/etc', 'btrfs /dev/sda2 rw,subvolid=264,subvol=/@/.snapshots/1/snapshot', '/etc belongs to the operating system.'];
        yield 'a place with a line break in its name' => ["/martin/.a\nb", self::EXT4, '/martin/.a?b is hidden'];
    }

    #[DataProvider('linksToForbiddenPlaces')]
    public function testALinkToAPlaceThatNoFolderMayNameIsFound(string $root, string $fileSystem, string $reason): void
    {
        $this->fill('1.flac');
        $this->mount($root, $fileSystem);

        self::assertStringStartsWith('/srv/music leads to another folder. ' . $reason, $this->probe()->misplaced('music', '/srv/music') ?? '');
    }

    public function testAnEmptyFolderIsRefusedAndAnyEntryMakesItPresent(): void
    {
        $this->mount('/mnt/films');
        self::assertSame(
            '/mnt/films is empty. If your media are on a drive or a network share, it is not mounted: mount it, for example with: sudo mount -a.'
            . ' If the folder is empty on purpose, put a file named empty.txt into it: touch \'/mnt/films/empty.txt\'',
            $this->probe()->problem('music', '/mnt/films'),
        );

        mkdir($this->directory . '/media/music/lost+found', 0000);
        self::assertNull($this->probe()->problem('music', '/mnt/films'));
        rmdir($this->directory . '/media/music/lost+found');
    }

    /** @return iterable<string, array{string, string, bool, string}> */
    public static function closedFolders(): iterable
    {
        $closed = 'Bånder reads your media as the user with the number 4711, and /srv/Anna\'s Müsik is closed to that user. ';
        yield 'another owner' => [self::EXT4, self::SELINUX, false, $closed . "Open it for reading with: sudo setfacl -R -m u:4711:rX,d:u:4711:rX '/srv/Anna'\\''s Müsik'"];
        yield 'a network share' => ['nfs4 nas:/export rw', self::SELINUX, false, $closed . 'Let that user read the folder on the computer that shares it.'];
        yield 'a drive without owners' => ['exfat /dev/sdc1 rw', self::SELINUX, false, $closed . 'Mount the drive or share with the options uid=4711,gid=4712.'];
        yield 'the owner itself' => [self::EXT4, self::SELINUX, true, $closed . "Open it for reading with: sudo chmod -R u+rX '/srv/Anna'\\''s Müsik'"];
    }

    #[DataProvider('closedFolders')]
    public function testAFolderClosedToTheUserIsRefusedWithWhatOpensIt(string $fileSystem, string $label, bool $owner, string $problem): void
    {
        $this->fill('1.flac');
        $this->mount("/srv/Anna's Müsik", $fileSystem, $label);
        $status = stat($this->directory . '/media/music');
        self::assertIsArray($status);
        $this->close(0000);
        $probe = $this->probe($owner ? $status['uid'] : 4711, 4712);

        self::assertSame(str_replace('4711', $owner ? (string) $status['uid'] : '4711', $problem), $probe->problem('music', "/srv/Anna's Müsik"));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function guardedFolders(): iterable
    {
        yield 'SELinux on a file system with labels' => [self::EXT4, self::SELINUX, "SELinux, which protects this computer, keeps Bånder out of /srv/music. Let Bånder read it with: sudo chcon -R -t container_file_t '/srv/music'"];
        yield 'SELinux on a file system without labels' => ['cifs //nas/music rw', self::SELINUX, 'SELinux, which protects this computer, keeps Bånder out of /srv/music. Mount the drive or share with the option context=system_u:object_r:container_file_t:s0.'];
        yield 'a share of the desktop' => ['fuse.sshfs nas:/music rw,user_id=1000', 'docker-default (enforce)', 'Only the user who mounted /srv/music may open it. Mount the drive or share with the option allow_other.'];
        yield 'an access list' => [self::EXT4, 'docker-default (enforce)', "Bånder reads your media as the user with the number 4711, and /srv/music is closed to that user. This command shows who may open it: getfacl '/srv/music'"];
    }

    /** The owner and mode here let the probe's user in, and still the folder does not open. */
    #[DataProvider('guardedFolders')]
    public function testAFolderThatItsModeWouldOpenIsRefusedWithWhatGuardsIt(string $fileSystem, string $label, string $problem): void
    {
        $this->fill('1.flac');
        $this->mount('/srv/music', $fileSystem, $label);
        $this->close(0005);

        self::assertSame($problem, $this->probe(4711, 4712)->problem('music', '/srv/music'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function privateContents(): iterable
    {
        yield 'a home' => ['.ssh/id_ed25519', 'private keys, in /data/.ssh'];
        yield 'homes' => ['anna/.gnupg/key', 'private keys, in /data/anna/.gnupg'];
        yield 'a system drive' => ['etc/passwd', 'an operating system with its users, in /data/etc/passwd'];
        yield 'a backup of a system drive' => ['backup/etc/passwd', 'an operating system with its users, in /data/backup/etc/passwd'];
        yield 'Docker\'s data' => ['docker/overlay2/x', 'Docker\'s own data, in /data/docker/volumes'];
        yield 'Docker\'s data with another image store' => ['docker/containers/x', 'Docker\'s own data, in /data/docker/volumes'];
    }

    #[DataProvider('privateContents')]
    public function testAFolderThatHoldsMoreThanMediaIsRefused(string $entry, string $what): void
    {
        $this->fill('Music/1.flac', $entry, ...(str_starts_with($entry, 'docker/') ? ['docker/volumes/x'] : []));
        $this->mount('/data');

        self::assertSame('/data holds ' . $what . '. Name a folder that holds only your media.', $this->probe()->contents('music', '/data'));
        self::assertNull($this->probe()->problem('music', '/data'), 'It can be read all the same.');
    }

    public function testASocketIsRefusedAtTheTopAndOneLevelBelowAndItsNameIsPrintedSafely(): void
    {
        $this->mount('/data');
        foreach (['agent.sock', "app\e[2J/x.sock"] as $entry) {
            $this->fill($entry);
            unlink($this->directory . '/media/music/' . $entry);
            // A socket's address has room for about a hundred bytes. A relative one would not do: a
            // thread-safe PHP keeps a working directory of its own, which the system does not know.
            $short = '/tmp/' . bin2hex(random_bytes(6));
            symlink(dirname($this->directory . '/media/music/' . $entry), $short);
            try {
                $socket = stream_socket_server('unix://' . $short . '/' . basename($entry));
                self::assertIsResource($socket);
            } finally {
                unlink($short);
            }
            self::assertSame(
                '/data holds a socket, through which a program on this computer can be controlled, in /data/' . str_replace("\e", '?', $entry) . '. Name a folder that holds only your media.',
                $this->probe()->contents('music', '/data'),
            );
            fclose($socket);
            unlink($this->directory . '/media/music/' . $entry);
        }
        self::assertNull($this->probe()->contents('music', '/data'));
    }

    public function testMediaMayHaveNamesLikeThoseOfASystem(): void
    {
        $this->fill('etc/1.flac', 'volumes/1.flac', 'Artist/volumes/1.flac', 'Artist/Album/.ssh/1.flac');
        // Seen from the container, a link leads into the image, which has users of its own.
        symlink('/', $this->directory . '/media/music/everything');
        $this->mount('/data');
        self::assertNull($this->probe()->contents('music', '/data'));
    }

    public function testAFileInPlaceOfAFolderIsRefused(): void
    {
        rmdir($this->directory . '/media/music');
        touch($this->directory . '/media/music');
        $this->mount('/srv/1.flac');
        self::assertSame('/srv/1.flac is a file, not a folder. Name the folder that holds your media.', $this->probe()->problem('music', '/srv/1.flac'));
        unlink($this->directory . '/media/music');
        mkdir($this->directory . '/media/music');
    }

    /** Without its mount, the probe would judge an empty directory of the image. */
    public function testAFolderThatIsNotMountedIsNotJudged(): void
    {
        $this->mount('/srv/music');
        $this->expectException(\RuntimeException::class);
        $this->probe()->problem('films', '/srv/films');
    }

    /** @return iterable<string, array{string, string, 2?:bool}> */
    public static function dockerMessages(): iterable
    {
        yield 'no folder' => ["docker: Error response from daemon: invalid mount config for type \"bind\": bind source path does not exist: /mnt/films\n\nRun 'docker run --help' for more information\n",
            'There is no folder /mnt/films. If it is on a drive or a network share, mount that first, for example with: sudo mount -a'];
        yield 'an old Docker client' => ['invalid argument "type=bind,…" for "--mount" flag: unexpected key \'bind-recursive\' in \'bind-recursive=readonly\'',
            'Docker or Linux on this computer is too old to keep a drive inside /mnt/films safe from changes. Update Docker to version 25 or newer and Linux to version 5.12 or newer.', true];
        yield 'an old kernel' => ['docker: Error response from daemon: failed to fulfil mount request: recursive read-only mounts are not supported',
            'Docker or Linux on this computer is too old to keep a drive inside /mnt/films safe from changes. Update Docker to version 25 or newer and Linux to version 5.12 or newer.', true];
        yield 'a share of the desktop' => ['docker: Error response from daemon: error while creating mount source path: stat /mnt/films: permission denied',
            'Docker may not open /mnt/films, because only the user who mounted it may. Mount the drive or share with the option allow_other.'];
        yield 'anything else' => ["\ndocker: Error response from daemon: no \e[2Jspace left\n\nRun 'docker run --help' for more information\n",
            'Docker cannot open /mnt/films. It says: docker: Error response from daemon: no ?[2Jspace left'];
        yield 'silence' => ['', 'Docker cannot open /mnt/films. It says: nothing'];
    }

    #[DataProvider('dockerMessages')]
    public function testDockersAnswerIsPutIntoWords(string $message, string $problem, bool $unprotected = false): void
    {
        self::assertSame($unprotected, MediaFolderProbe::unprotected('/mnt/films', $message));
        self::assertSame($problem, MediaFolderProbe::dockerProblem('/mnt/films', $message));
    }

    public function testTheNameOfAFolderSaysNothingAboutItsProtection(): void
    {
        self::assertFalse(MediaFolderProbe::unprotected('/srv/rro', 'bind source path does not exist: /srv/rro'));
        self::assertFalse(MediaFolderProbe::unprotected('/srv/recursive readonly', 'stat /srv/recursive readonly: permission denied'));
    }

    private function close(int $mode): void
    {
        chmod($this->directory . '/media/music', $mode);
        clearstatcache();
        if (is_readable($this->directory . '/media/music')) {
            self::markTestSkipped('The superuser may read every directory.');
        }
    }
}
