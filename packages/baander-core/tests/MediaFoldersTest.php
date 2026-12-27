<?php

declare(strict_types=1);

namespace Baander\Core\Tests;

use Baander\Core\MediaFolders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaFoldersTest extends TestCase
{
    private const string APPLICATION_ROOT = '/application';

    /** @return iterable<string, array{string}> */
    public static function admittedFolders(): iterable
    {
        foreach ([
            '/srv/music', '/srv', '/mnt', '/mnt/nas/films', '/media/anna/Drive', '/data', '/opt/media', '/library', '/libretti/opera', '/homes/anna', '/variety', '/runs', '/tmpfs',
            '/home/anna/Music', '/home/anna/Music/.hidden/deeper', '/var/home/anna/Music', '/var/home/anna/Music/live', '/var/mnt/drive', '/var/mnt/drive/films', '/var/srv', '/var/srv/music', '/sysroots',
            '/run/media/anna/Drive', '/run/media/anna/Drive/films',
            '/srv/Müsik & Film', '/srv/På tur/Æbler', '/srv/日本の音楽', '/srv/ leading', '/srv/...and more', '/srv/a.b', '/srv/..hidden', "/srv/Rock 'n' Roll", '/srv/100% $HOME #1 = `x`; (live) [2]',
        ] as $folder) {
            yield $folder => [$folder];
        }
    }

    #[DataProvider('admittedFolders')]
    public function testAFolderWithMediaIsAdmitted(string $folder): void
    {
        self::assertNull(MediaFolders::problem($folder, self::APPLICATION_ROOT));
        self::assertSame([], MediaFolders::problems(['music' => $folder], self::APPLICATION_ROOT));
        self::assertNull(MediaFolders::mountProblem($folder, self::APPLICATION_ROOT));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedPlaces(): iterable
    {
        yield 'the root' => ['/', '/ is the whole computer, with its keys and passwords. Name the folder with your media, for example /srv/music.'];
        yield 'all homes' => ['/home', '/home holds the homes of all users. Name the folder with your media, for example /home/anna/Music.'];
        yield 'all homes below /var' => ['/var/home', '/var/home holds the homes of all users. Name the folder with your media, for example /var/home/anna/Music.'];
        yield 'a whole home' => ['/home/martin', '/home/martin is a whole home, with private files such as keys and passwords. Name the folder with your media, for example /home/martin/Music.'];
        yield 'a whole home below /var' => ['/var/home/martin', '/var/home/martin is a whole home, with private files such as keys and passwords. Name the folder with your media, for example /var/home/martin/Music.'];
        yield 'keys' => ['/home/martin/.ssh', '/home/martin/.ssh is in a hidden folder of a home, where programs keep keys and passwords. Name the folder with your media, for example /home/martin/Music.'];
        yield 'below a hidden folder' => ['/var/home/martin/.local/share/music', '/var/home/martin/.local/share/music is in a hidden folder of a home, where programs keep keys and passwords. Name the folder with your media, for example /var/home/martin/Music.'];
        foreach (['/root', '/root/Music'] as $folder) {
            yield $folder => [$folder, $folder . ' belongs to the home of the administrator, with private files such as keys and passwords. Put your media in a folder of its own, for example /srv/music, and name that.'];
        }
        foreach (['/tmp', '/tmp/music'] as $folder) {
            yield $folder => [$folder, $folder . ' is for temporary files, which the system deletes, and for sockets. Put your media in a folder of its own, for example /srv/music, and name that.'];
        }
        foreach (['/boot', '/sysroot', '/sysroot/home/anna/Music', '/var/srvs', '/etc', '/etc/ssl/private', '/dev', '/dev/shm', '/proc', '/proc/1/root', '/sys', '/usr', '/usr/local/music', '/bin', '/sbin',
            '/lib', '/lib/firmware', '/lib32', '/lib64', '/libx32', '/libexec/music',
            '/var', '/var/lib/docker', '/var/lib/docker/volumes/music', '/var/run', '/var/run/docker.sock', '/var/tmp', '/var/www', '/var/homes/anna'] as $folder) {
            yield $folder => [$folder, $folder . ' belongs to the operating system. Put your media in a folder of its own, for example /srv/music, and name that.'];
        }
        foreach (['/run', '/run/docker.sock', '/run/user/1000', '/run/user/1000/gvfs/smb-share', '/run/mediator/anna/Drive'] as $folder) {
            yield $folder => [$folder, $folder . ' is where running programs keep their sockets. Mount the drive or the network share at a path of its own, for example /mnt/music, and name that.'];
        }
        foreach (['/run/media', '/run/media/anna'] as $folder) {
            yield $folder => [$folder, $folder . ' can hold several drives. Name one drive, or a folder on it, for example /run/media/anna/Music.'];
        }
        yield 'all drives below /var' => ['/var/mnt', '/var/mnt can hold several drives. Name one drive, or a folder on it, for example /var/mnt/music.'];
        yield 'the operator\'s own files' => ['/operator', '/operator cannot be a media folder, because Bånder\'s own containers use /operator. Put your media in another folder, for example /srv/music, and name that.'];
        yield 'inside the application' => ['/application/music', '/application/music cannot be a media folder, because Bånder\'s own containers use /application. Put your media in another folder, for example /srv/music, and name that.'];
    }

    #[DataProvider('refusedPlaces')]
    public function testAPlaceWithoutMediaIsRefusedWithWhatToNameInstead(string $folder, string $problem): void
    {
        self::assertSame($problem, MediaFolders::problem($folder, self::APPLICATION_ROOT));
    }

    public function testAFolderAboveTheApplicationIsRefused(): void
    {
        self::assertStringContainsString('Bånder\'s own containers use /srv/baander.', MediaFolders::problem('/srv', '/srv/baander') ?? '');
        self::assertNull(MediaFolders::problem('/srv/baander-music', '/srv/baander'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedPaths(): iterable
    {
        yield 'no path' => ['', 'A media folder has no path. Write its full path, for example /srv/music.'];
        yield 'a relative path' => ['music', 'music is not a full path. Write it from the first slash on, for example /srv/music.'];
        yield 'a home shortcut' => ['~/Music', '~/Music is not a full path. Write it from the first slash on, for example /srv/music.'];
        yield 'a slash at the end' => ['/srv/music/', 'Write /srv/music/ without the slash at the end.'];
        foreach (['/srv/../etc', '/srv/music/..', '/srv/./music', '/srv/music/.', '/srv//music', '//etc', '/..'] as $folder) {
            yield $folder => [$folder, $folder . ' contains ".", ".." or a double slash. Write the path that the command realpath prints for the folder.'];
        }
        yield 'a comma' => ['/srv/music,dst=/usr', 'The name of /srv/music,dst=/usr contains a comma, which Bånder cannot pass on to Docker. Rename the folder.'];
        yield 'a colon' => ['/srv/music:rw', 'The name of /srv/music:rw contains a colon, which Bånder cannot pass on to Docker. Rename the folder.'];
        yield 'a double quotation mark' => ['/srv/12"', 'The name of /srv/12" contains a double quotation mark, which Bånder cannot pass on to Docker. Rename the folder.'];
        yield 'a backslash' => ['/srv/a\\b', 'The name of /srv/a\\b contains a backslash, which Bånder cannot pass on to Docker. Rename the folder.'];
        foreach (['NUL' => "\0", 'tab' => "\t", 'line feed' => "\n", 'escape' => "\e", 'delete' => "\x7f", 'next line' => "\u{85}", 'C1 introducer' => "\u{9b}"] as $name => $character) {
            yield $name => ['/srv/ü' . $character . 'b', 'The name of /srv/ü?b contains a control character, such as a line break. Rename the folder.'];
        }
        yield 'a line feed at the end' => ["/srv/music\n", 'The name of /srv/music? contains a control character, such as a line break. Rename the folder.'];
        yield 'bytes that are not UTF-8' => ["/srv/M\xfcsik", 'The name of /srv/M?sik is not UTF-8 text. Rename the folder.'];
        yield 'an escape sequence in bytes that are not UTF-8' => ["/srv/\xff\e[2J", 'The name of /srv/??[2J is not UTF-8 text. Rename the folder.'];
        yield 'a path no system call takes' => ['/' . str_repeat('a', 4096), 'The path of a media folder is longer than 4096 bytes. Choose a folder with a shorter path.'];
    }

    #[DataProvider('refusedPaths')]
    public function testAPathThatCannotBeMountedIsRefusedNewAndSaved(string $folder, string $problem): void
    {
        self::assertSame($problem, MediaFolders::problem($folder, self::APPLICATION_ROOT));
        self::assertSame($problem, MediaFolders::mountProblem($folder, self::APPLICATION_ROOT));
    }

    public function testANameThatEndsInWhiteSpaceIsRefused(): void
    {
        foreach ([' ', "\u{a0}", "\u{2003}", "\u{3000}"] as $space) {
            self::assertSame(
                'The name of /srv/music' . $space . ' ends with a space, which Docker refuses. Rename the folder.',
                MediaFolders::problem('/srv/music' . $space, self::APPLICATION_ROOT),
            );
        }
        self::assertNull(MediaFolders::problem('/srv/music /live', self::APPLICATION_ROOT));
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function overlappingFolders(): iterable
    {
        yield 'the second inside the first' => [['/srv/music', '/srv/music/live'], '/srv/music/live and /srv/music overlap: one lies inside the other. Name only one of them.'];
        yield 'the first inside the second' => [['/srv/music/live', '/srv/music'], '/srv/music and /srv/music/live overlap: one lies inside the other. Name only one of them.'];
        yield 'the same folder' => [['/srv/music', '/srv/music'], '/srv/music is named twice. Name it once.'];
    }

    /** @param list<string> $folders */
    #[DataProvider('overlappingFolders')]
    public function testTheLaterOfTwoOverlappingFoldersIsRefused(array $folders, string $problem): void
    {
        self::assertSame(
            ['second' => $problem],
            MediaFolders::problems(['first' => $folders[0], 'other' => '/mnt/films', 'second' => $folders[1]], self::APPLICATION_ROOT),
        );
    }

    public function testFoldersBesideEachOtherAndEveryRefusalAreNamedByTheirKey(): void
    {
        self::assertSame([], MediaFolders::problems(['music' => '/srv/music', 'more' => '/srv/music 2', 'films' => '/srv/films'], self::APPLICATION_ROOT));

        $problems = MediaFolders::problems(['home' => '/home/anna', 'music' => '/home/anna/Music', 'keys' => '/etc'], self::APPLICATION_ROOT);
        self::assertSame(['home', 'keys'], array_keys($problems), 'A refused folder refuses no other one.');
    }

    /** @return iterable<string, array{string}> */
    public static function namesNoSlugHas(): iterable
    {
        foreach (['', 'My-Music', 'my_music', 'my--music', '-music', 'music-', 'müsik', '../etc', 'a/b', "music\n", str_repeat('a', 256)] as $name) {
            yield json_encode($name, JSON_THROW_ON_ERROR) => [$name];
        }
    }

    #[DataProvider('namesNoSlugHas')]
    public function testANameThatIsNoSlugIsRefused(string $name): void
    {
        $problem = MediaFolders::problems([$name => '/srv/music'], self::APPLICATION_ROOT)[$name];
        self::assertSame('The name "' . str_replace("\n", '?', $name) . '" cannot be used for a media folder. Use lowercase letters and digits, with single hyphens between them, for example my-music.', $problem);
        self::assertNull(MediaFolders::nameProblem('2024'));
        self::assertNull(MediaFolders::nameProblem('my-music-2'));
    }

    public function testAFolderSharedWithDockerOrTheInstallationIsRefused(): void
    {
        $owners = ['Docker' => '/mnt/fast/docker', 'this installation of Bånder' => '/home/anna/baander/'];
        self::assertSame([
            'fast' => '/mnt/fast cannot be a media folder, because Docker keeps its files in /mnt/fast/docker. Name a folder that neither holds that one nor lies in it.',
            'volume' => '/mnt/fast/docker/volumes/x cannot be a media folder, because Docker keeps its files in /mnt/fast/docker. Name a folder that neither holds that one nor lies in it.',
            'own' => '/home/anna/baander/music cannot be a media folder, because this installation of Bånder keeps its files in /home/anna/baander/. Name a folder that neither holds that one nor lies in it.',
        ], MediaFolders::problems([
            'fast' => '/mnt/fast', 'music' => '/mnt/fast/music', 'volume' => '/mnt/fast/docker/volumes/x', 'own' => '/home/anna/baander/music', 'films' => '/home/anna/baander films',
        ], self::APPLICATION_ROOT, $owners));
    }

    public function testTooManyFoldersAreRefusedWithHowManyFit(): void
    {
        $folders = [];
        for ($number = 1; $number <= 60; ++$number) {
            $folders['folder-' . $number] = '/run/media/anna/Films and series/' . $number;
        }
        $problems = MediaFolders::problems($folders, self::APPLICATION_ROOT);
        self::assertCount(1, $problems);
        $refused = (string) array_key_first($problems);
        $fit = (int) substr($refused, strlen('folder-')) - 1;
        self::assertGreaterThan(20, $fit);
        self::assertSame(
            'Only ' . $fit . ' of the 60 media folders fit, up to the one before /run/media/anna/Films and series/' . ($fit + 1) . '. Name fewer folders, for example one folder that holds several of them.',
            $problems['folder-' . ($fit + 1)],
        );
        $fitting = array_slice($folders, 0, $fit, preserve_keys: true);
        self::assertSame([], MediaFolders::problems($fitting, self::APPLICATION_ROOT));
    }

    public function testMountsAreReadOnlySourcesBelowOneDirectory(): void
    {
        self::assertSame([
            ['source' => '/srv/music', 'target' => '/media/music', 'role' => 'source', 'readOnly' => true],
            ['source' => '/srv/2024', 'target' => '/media/2024', 'role' => 'source', 'readOnly' => true],
        ], MediaFolders::mounts(['music' => '/srv/music', '2024' => '/srv/2024']));
    }

    public function testOverlapIsJudgedByWholeNames(): void
    {
        self::assertTrue(MediaFolders::overlap('/mnt/fast', '/mnt/fast/docker'));
        self::assertTrue(MediaFolders::overlap('/mnt/fast/docker', '/mnt/fast'));
        self::assertTrue(MediaFolders::overlap('/mnt/fast', '/mnt/fast'));
        self::assertTrue(MediaFolders::overlap('/mnt/fast', '/mnt/fast/'));
        self::assertTrue(MediaFolders::overlap('/mnt/fast/docker/', '/mnt/fast'));
        self::assertTrue(MediaFolders::overlap('/mnt/fast', '/'));
        self::assertFalse(MediaFolders::overlap('/mnt/fast', '/mnt/faster'));
    }

    /** @return iterable<string, array{string}> */
    public static function placesTheRuleRefusesButASavedDeploymentMayUse(): iterable
    {
        foreach (['/tmp/music', '/home/anna', '/home/anna/.music', '/root/music', '/boot/music', '/var/lib/music', '/run/media/anna', '/lib32/music', '/srv/music '] as $folder) {
            yield $folder => [$folder];
        }
    }

    #[DataProvider('placesTheRuleRefusesButASavedDeploymentMayUse')]
    public function testARefusedPlaceDoesNotStopASavedDeployment(string $folder): void
    {
        self::assertNotNull(MediaFolders::problem($folder, self::APPLICATION_ROOT));
        self::assertNull(MediaFolders::mountProblem($folder, self::APPLICATION_ROOT));
    }

    /** @return iterable<string, array{string}> */
    public static function runtimeOfTheOperator(): iterable
    {
        foreach (['/operator', '/operator/manifest.json', '/var', '/var/run', '/var/run/docker.sock', '/run', '/run/docker.sock', '/etc', '/proc', '/sys', '/dev', '/bin', '/sbin', '/usr/local', '/lib', '/lib64', '/application', '/application/vendor'] as $folder) {
            yield $folder => [$folder];
        }
    }

    #[DataProvider('runtimeOfTheOperator')]
    public function testASavedFolderNeverCoversTheOperatorsOwnRuntime(string $folder): void
    {
        self::assertStringContainsString('own containers use', MediaFolders::mountProblem($folder, self::APPLICATION_ROOT) ?? '');
    }
}
