<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class TurnkeyInstallScriptTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-install-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/bin', 0700, true);
        $this->writeExecutable('docker', <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
role() {
    case "$1" in
        *baander-operator:*) echo operator ;;
        *) echo application ;;
    esac
}
printf '%s\n' "$*" >> "$DOCKER_LOG"
if [[ ${1:-} == info ]]; then
    case "$*" in
        *DockerRootDir*) printf '%s\n' /var/lib/docker ;;
        *) printf '%s\n' '["name=seccomp,profile=builtin"]' ;;
    esac
    exit 0
fi
case "${1:-} ${2:-}" in
    'image inspect') [[ " ${FAKE_IMAGES:-operator application} " == *" $(role "$3") "* ]]; exit ;;
    'pull --quiet') [[ -z ${FAKE_PULL_FAILS:-} ]] || exit 1; echo "$3" >> "$DOCKER_LOG.pulled"; exit 0 ;;
    'volume inspect') exit "${FAKE_VOLUME_STATUS:-1}" ;;
    'ps --quiet') [[ -z ${FAKE_PS_FAILS:-} ]] || exit 1; printf '%s\n' "${FAKE_WEB:-}"; exit 0 ;;
    'exec '*) [[ -z ${FAKE_EXEC_FAILS:-} ]] || exit 1; printf '%s\n' "${FAKE_LIBRARIES_JSON:-[]}"; exit 0 ;;
esac
if [[ ${1:-} == run && $* == *' --entrypoint test '* ]]; then
    [[ -n ${FAKE_COPY:-} && ${!#} == "/storage/media/$FAKE_COPY" ]]
    exit
fi
if [[ ${1:-} == run && $* == *' bin/check-media-folders.php '* ]]; then
    while [[ $1 != -n ]]; do image=$1; shift; done
    shift 2
    if [[ " ${FAKE_OLD_IMAGES:-} " == *" $(role "$image") "* ]] \
        && ! { [[ -n ${FAKE_PULL_UPDATES:-} ]] && grep -qxF "$image" "$DOCKER_LOG.pulled" 2>/dev/null; }; then
        echo 'Could not open input file: bin/check-media-folders.php' >&2
        exit 1
    fi
    entry="${!#}"
    [[ $1 != paths ]] || entry=$2
    answer="$TEST_DIRECTORY/answers/$1-${entry%%=*}"
    if [[ -f $answer ]]; then
        cat "$answer"
        exit "$(cat "$answer.status")"
    fi
    [[ $1 != mounted ]] || exit 0
    # The rule refuses temporary directories, where these tests keep their folders.
    status=0
    php -n "$CHECK_SCRIPT" "${@//"$TEST_DIRECTORY"//srv/test}" > "$TEST_DIRECTORY/answer" || status=$?
    sed "s#/srv/test#$TEST_DIRECTORY#g" "$TEST_DIRECTORY/answer"
    exit "$status"
fi
if [[ ${1:-} == run ]]; then
    exit 0
fi
if [[ ${1:-} == compose && ${2:-} == version ]]; then
    echo 'Docker Compose version v2.40.0'
    exit 0
fi
if [[ ${1:-} == compose ]]; then
    # The real one reads its standard input to the end, also when the command inside needs none.
    [[ " $* " != *' exec '* || " $* " == *' app:user:create '* ]] || cat > /dev/null
    case " $* " in
        *' compose up '*)
            printf 'folders in the environment of Compose: %s\n' "${BAANDER_MEDIA_FOLDERS-none}" >> "$DOCKER_LOG"
            ;;
        *" app:user:create "*)
            cat > "$DOCKER_STDIN"
            ;;
        *" app:user:list "*)
            printf '%s\n' "${FAKE_USERS_JSON:-[]}"
            ;;
        *" app:library:list "*)
            printf '%s\n' "${FAKE_LIBRARIES_JSON:-[]}"
            ;;
    esac
    exit 0
fi
exit 0
SH);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    private function writeExecutable(string $name, string $contents): string
    {
        $path = $this->directory . '/bin/' . $name;
        file_put_contents($path, $contents);
        chmod($path, 0755);

        return $path;
    }

    /**
     * @param list<string>         $arguments
     * @param array<string,string> $environment
     * @return array{status:int, stdout:string, stderr:string}
     */
    private function runInstaller(array $arguments, array $environment = []): array
    {
        return $this->runProcess(
            ['bash', dirname(__DIR__, 3) . '/deploy/compose/install.sh', ...$arguments],
            $environment,
        );
    }

    /**
     * @param list<string>         $arguments
     * @param array<string,string> $environment
     * @return array{status:int, stdout:string, stderr:string}
     */
    private function runPipedInstaller(array $arguments, array $environment = []): array
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/compose/install.sh');

        return $this->runProcess(['bash', '-s', '--', ...$arguments], $environment, $script);
    }

    /**
     * @param non-empty-list<string> $command
     * @param array<string,string> $environment
     * @return array{status:int, stdout:string, stderr:string}
     */
    private function runProcess(array $command, array $environment = [], ?string $stdin = null): array
    {
        $inherited = array_filter(getenv(), static fn(string $key): bool => !str_starts_with($key, 'BAANDER_'), ARRAY_FILTER_USE_KEY);
        $environment = array_replace($inherited, [
            'PATH' => $this->directory . '/bin:' . getenv('PATH'),
            'DOCKER_LOG' => $this->directory . '/docker.log',
            'DOCKER_STDIN' => $this->directory . '/docker.stdin',
            'TEST_DIRECTORY' => $this->directory,
            'CHECK_SCRIPT' => dirname(__DIR__, 3) . '/bin/check-media-folders.php',
        ], $environment);
        $executor = new EngineExecutor(ExecutionContext::bounded(60, []));
        try {
            $result = $executor->run(
                new ProcessSpec($command, $this->directory, $environment, stdin: $stdin ?? '', replaceEnvironment: true),
                new CompletionPolicy(null),
            );
        } finally {
            $executor->close();
        }

        return ['status' => $result->exitCode, 'stdout' => $result->stdout, 'stderr' => $result->stderr];
    }

    public function testCreatesTheDeploymentAdminAndACopiedMediaLibraryFromOneCommand(): void
    {
        $root = dirname(__DIR__, 3);
        $install = $this->directory . '/install';
        $media = $this->directory . '/music';
        mkdir($media, 0700, true);
        file_put_contents($media . '/song.flac', 'audio');

        $result = $this->runInstaller([
            '--dir', $install,
            '--port', '18080',
            '--origin', 'http://localhost:18080',
            '--size', '4',
            '--capability', 'remux',
            '--admin-email', 'admin@baander.test',
            '--admin-name', 'Ada Admin',
            '--copy-media',
            '--media', $media,
            '--library-slug', 'my-music',
            '--library-name', 'My Music',
        ]);
        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString('Bånder is running at http://localhost:18080', $result['stdout']);
        self::assertStringContainsString('Administrator:     admin@baander.test', $result['stdout']);
        self::assertMatchesRegularExpression('/Generated password: ([0-9a-f]{48})/', $result['stdout']);
        preg_match('/Generated password: ([0-9a-f]{48})/', $result['stdout'], $password);

        self::assertFileEquals($root . '/deploy/compose/docker-compose.yml', $install . '/docker-compose.yml');
        $env = (string) file_get_contents($install . '/.env');
        foreach ([
            'BAANDER_NAME=baander',
            'BAANDER_VERSION=latest',
            'BAANDER_ORIGIN=http://localhost:18080',
            'BAANDER_LISTEN_ADDRESS=127.0.0.1',
            'BAANDER_LISTEN_PORT=18080',
            'BAANDER_SIZE=4',
            'BAANDER_CAPABILITY=remux',
        ] as $line) {
            self::assertStringContainsString($line . "\n", $env);
        }
        self::assertSame(0600, fileperms($install . '/.env') & 0777);
        self::assertSame($password[1], trim((string) file_get_contents($this->directory . '/docker.stdin')));

        $log = (string) file_get_contents($this->directory . '/docker.log');
        foreach ([
            'compose up -d --wait',
            'compose -p baander exec -T web php bin/console --no-interaction -q app:auth:setup-clients --origin=http://localhost:18080',
            'compose -p baander exec -T web php bin/console --no-interaction app:user:list --json --limit=100',
            'compose -p baander exec -T web php bin/console --no-interaction -q app:user:create admin@baander.test Ada Admin --password --role=super-admin --force',
            'run --rm --network none --user 0:0 --security-opt label=disable --entrypoint sh --mount type=volume,src=baander-media,dst=/storage/media --mount type=bind,src=' . $media . ',dst=/import,readonly ghcr.io/baander-app/baander:latest -ec mkdir -p "/storage/media/$1" && cp -R /import/. "/storage/media/$1/" && chown -R www-data:www-data "/storage/media/$1" sh my-music',
            'compose -p baander exec -T web php bin/console --no-interaction -q app:library:create My Music /storage/media/my-music music --slug my-music',
            'compose -p baander exec -T web php bin/console --no-interaction -q app:library:scan my-music',
        ] as $line) {
            self::assertStringContainsString($line, $log);
        }
        self::assertStringNotContainsString($password[1], (string) file_get_contents($this->directory . '/docker.log'));
        self::assertStringNotContainsString('BAANDER_MEDIA_FOLDERS', $env);
        self::assertStringNotContainsString('BAANDER_INSTALL_DIR', $env);
        self::assertStringNotContainsString('check-media-folders', $log);
    }

    public function testTheAnnouncedNameIsWrittenAsComposeReadsItUnchanged(): void
    {
        $install = $this->directory . '/install';

        $result = $this->runInstaller(['--dir', $install, '--origin', 'http://192.168.1.10:8080'], ['BAANDER_ANNOUNCE_AS' => "Ada's room #1 for $5"]);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString("BAANDER_ANNOUNCE_AS='Ada\\'s room #1 for $5'\n", (string) file_get_contents($install . '/.env'));
    }

    public function testExistingAdminAndLibraryAreLeftUnchanged(): void
    {
        $install = $this->directory . '/install';
        $media = $this->directory . '/music';
        mkdir($media, 0700, true);

        $result = $this->runInstaller([
            '--dir', $install,
            '--admin-email', 'admin@baander.test',
            '--admin-password', 'a-supplied-password',
            '--copy-media',
            '--media', $media,
            '--library-slug', 'my-music',
        ], [
            'FAKE_USERS_JSON' => "[\n    {\n        \"email\": \"admin@baander.test\"\n    }\n]",
            'FAKE_LIBRARIES_JSON' => "[\n    {\n        \"slug\": \"my-music\"\n    }\n]",
        ]);
        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString('Administrator admin@baander.test already exists', $result['stdout']);
        self::assertStringContainsString('Library my-music already exists', $result['stdout']);
        self::assertStringNotContainsString('a-supplied-password', $result['stdout']);
        self::assertFileDoesNotExist($this->directory . '/docker.stdin');

        $log = (string) file_get_contents($this->directory . '/docker.log');
        self::assertStringNotContainsString('app:user:create', $log);
        self::assertStringNotContainsString('docker run', $log);
        self::assertStringNotContainsString("\nrun ", $log);
        self::assertStringNotContainsString('app:library:create', $log);
        self::assertStringNotContainsString('app:library:scan', $log);
    }

    public function testThePipedInstallCommandsDownloadsTheComposeFile(): void
    {
        $root = dirname(__DIR__, 3);
        $install = $this->directory . '/piped-install';
        $this->writeExecutable('curl', <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >> "$CURL_LOG"
output=""
while (($# > 0)); do
    case "$1" in
        -o) output=$2; shift 2 ;;
        --retry|--max-time) shift 2 ;;
        *) shift ;;
    esac
done
cp "$FAKE_COMPOSE_SOURCE" "$output"
SH);

        $result = $this->runPipedInstaller(
            ['--dir', $install, '--admin-email', 'admin@baander.test', '--admin-password', 'a-supplied-password', '--media', $this->folder('Songs')],
            [
                'CURL_LOG' => $this->directory . '/curl.log',
                'FAKE_COMPOSE_SOURCE' => $root . '/deploy/compose/docker-compose.yml',
            ],
        );
        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertFileEquals($root . '/deploy/compose/docker-compose.yml', $install . '/docker-compose.yml');
        $curl = (string) file_get_contents($this->directory . '/curl.log');
        self::assertStringContainsString('-fsSL', $curl);
        self::assertStringContainsString('https://raw.githubusercontent.com/baander-app/baander/master/deploy/compose/docker-compose.yml', $curl);
        $log = (string) file_get_contents($this->directory . '/docker.log');
        self::assertStringContainsString('compose up -d --wait', $log);
        self::assertSame('a-supplied-password', trim((string) file_get_contents($this->directory . '/docker.stdin')));
        self::assertStringContainsString('app:library:scan', $log);
        self::assertStringContainsString('Bånder is running at http://localhost:8080', $result['stdout']);
    }

    public function testAnInstallerWhoseDownloadBrokeOffRunsNothing(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/compose/install.sh');
        $result = $this->runProcess(['bash', '-s', '--', '--dir', $this->directory . '/cut'], stdin: substr($script, 0, -200));

        self::assertNotSame(0, $result['status']);
        self::assertFileDoesNotExist($this->directory . '/docker.log');
        self::assertDirectoryDoesNotExist($this->directory . '/cut');
    }

    /** @return string a folder with one song in it */
    private function folder(string $name): string
    {
        $folder = $this->directory . '/' . $name;
        mkdir($folder, 0700, true);
        file_put_contents($folder . '/song.flac', 'audio');

        return $folder;
    }

    /** The folder check in the images answers so for this mode and folder. */
    private function answerCheck(string $mode, string $name, int $status, string $output): void
    {
        is_dir($this->directory . '/answers') || mkdir($this->directory . '/answers', 0700);
        file_put_contents($this->directory . '/answers/' . $mode . '-' . $name, $output);
        file_put_contents($this->directory . '/answers/' . $mode . '-' . $name . '.status', (string) $status);
    }

    private function log(): string
    {
        return (string) @file_get_contents($this->directory . '/docker.log');
    }

    /** @return array<string, array{int, int, string|false}> mode, time and contents by path */
    private static function snapshot(string $directory): array
    {
        clearstatcache();
        $snapshot = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $file) {
            $snapshot[$file->getPathname()] = [$file->getPerms(), $file->getMTime(), $file->isFile() ? file_get_contents($file->getPathname()) : false];
        }
        ksort($snapshot);

        return $snapshot;
    }

    public function testFoldersAreReadWhereTheyAreWithTheOptionsGivenForEach(): void
    {
        $install = $this->directory . '/install';
        $music = $this->folder("Rock 'n' Roll & Müsik \$HOME #1");
        $films = $this->folder('films');
        $series = $this->folder('series');
        $before = array_map(self::snapshot(...), [$music, $films, $series]);

        // The options before the first folder belong to it, and those after a folder to that one.
        $result = $this->runInstaller([
            '--dir', $install, '--library-slug', 'my-music',
            '--media', $music,
            '--media', $films, '--media-type', 'movie', '--library-name', 'Our Films',
            '--media=' . $series, '--library-name=Series', '--media-type=tv_show',
        ]);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertSame($before, array_map(self::snapshot(...), [$music, $films, $series]));
        $folders = str_replace("'", "\\'", 'my-music=' . $music . ':our-films=' . $films . ':series=' . $series);
        $env = (string) file_get_contents($install . '/.env');
        self::assertStringContainsString("\nBAANDER_MEDIA_FOLDERS='" . $folders . "'\nBAANDER_INSTALL_DIR=" . $install . "\n", $env);
        $log = $this->log();
        $console = 'compose -p baander exec -T web php bin/console --no-interaction -q ';
        foreach ([
            $console . "app:library:create Rock 'n' Roll & Müsik \$HOME #1 /media/my-music music --slug my-music\n",
            $console . "app:library:create Our Films /media/our-films movie --slug our-films\n",
            $console . "app:library:create Series /media/series tv_show --slug series\n",
            $console . "app:library:scan my-music\n", $console . "app:library:scan our-films\n", $console . "app:library:scan series\n",
        ] as $line) {
            self::assertStringContainsString($line, $log);
        }
        self::assertStringNotContainsString('/import', $log);
        self::assertStringContainsString('Our Films (' . $films . ', read where it is, movie)', $result['stdout']);

        $looks = array_filter(explode("\n", $log), static fn(string $line): bool => str_contains($line, ' mounted ')) |> array_values(...);
        self::assertCount(3, $looks);
        self::assertStringContainsString(' --network none --cap-drop ALL --security-opt no-new-privileges --read-only --mount type=bind,src=' . $music
            . ',dst=/media/my-music,readonly,bind-propagation=rprivate,bind-recursive=readonly --entrypoint php ghcr.io/baander-app/baander:latest -n bin/check-media-folders.php mounted my-music=' . $music, $looks[0]);
        self::assertStringNotContainsString('label=disable', $looks[0]);
        self::assertStringNotContainsString('--user', $looks[0]);
        self::assertLessThan(strpos($log, 'compose up -d --wait'), strrpos($log, ' mounted '), 'Every folder is looked at before the start.');
        self::assertStringNotContainsString("\npull ", $log, 'Images that are there and know the check are not downloaded.');
    }

    public function testTheNameOfAFolderBecomesItsLibrary(): void
    {
        $install = $this->directory . '/install';
        $folder = $this->folder('Müsik & Film');
        $result = $this->runInstaller(['--dir', $install], ['BAANDER_MEDIA_DIR' => $folder . '/', 'BAANDER_MEDIA_TYPE' => 'movie']);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertMatchesRegularExpression('#app:library:create Müsik & Film (/media/(m-+sik-film)) movie --slug \2\n#u', $this->log());
        self::assertMatchesRegularExpression("#\nBAANDER_MEDIA_FOLDERS='m-+sik-film=" . preg_quote($folder, '#') . "'\n#", (string) file_get_contents($install . '/.env'));
    }

    public function testALaterRunKeepsTheFoldersAndAddsNewOnes(): void
    {
        $install = $this->directory . '/install';
        $music = $this->folder("Rock 'n' Roll");
        $films = $this->folder('films');
        self::assertSame(0, $this->runInstaller(['--dir', $install, '--media', $music, '--library-slug', 'music'])['status']);
        $saved = (string) file_get_contents($install . '/.env');

        unlink($this->directory . '/docker.log');
        $result = $this->runInstaller(['--dir', $install]);
        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertSame($saved, (string) file_get_contents($install . '/.env'));
        self::assertStringContainsString(' mounted --saved music=' . $music, $this->log(), 'A saved folder is looked at too.');
        self::assertStringNotContainsString('app:library:create', $this->log());

        $libraries = ['FAKE_WEB' => 'web', 'FAKE_LIBRARIES_JSON' => self::libraries(['music' => '/media/music'])];
        $result = $this->runInstaller(['--dir', $install, '--media', $music, '--library-slug', 'music', '--media', $films, '--media-type', 'movie'], $libraries);
        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString("\nBAANDER_MEDIA_FOLDERS='music=" . str_replace("'", "\\'", $music) . ':films=' . $films . "'\n", (string) file_get_contents($install . '/.env'));
        self::assertStringContainsString('Library music already exists', $result['stdout']);
        self::assertStringContainsString('app:library:create films /media/films movie --slug films', $this->log());
        self::assertSame(1, substr_count($this->log(), 'app:library:create'));

        // A copy made later leaves the folders alone.
        $copied = $this->folder('copied');
        $result = $this->runInstaller(['--dir', $install, '--media', $copied], ['BAANDER_COPY_MEDIA' => 'true']);
        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringNotContainsString($copied, (string) file_get_contents($install . '/.env'));
        self::assertStringContainsString('app:library:create copied /storage/media/copied music --slug copied', $this->log());
    }

    /** @param array<string,string> $libraries paths by slug */
    private static function libraries(array $libraries): string
    {
        $slugs = array_keys($libraries);
        $resources = array_map(static fn(string $slug, string $path): array => ['publicId' => 'x', 'name' => $slug, 'slug' => $slug, 'path' => $path, 'type' => 'music'], $slugs, $libraries);

        return json_encode($resources, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /** @return iterable<string, array{array<string,string>}> */
    public static function serversWithACopy(): iterable
    {
        yield 'a server that runs' => [['FAKE_WEB' => 'web', 'FAKE_LIBRARIES_JSON' => self::libraries(['films' => '/media/films', 'music' => '/storage/media/music'])]];
        yield 'a library made by hand' => [['FAKE_WEB' => 'web', 'FAKE_LIBRARIES_JSON' => self::libraries(['music' => '/storage/media', 'films' => '/media/films'])]];
    }

    /** @param array<string,string> $server */
    #[DataProvider('serversWithACopy')]
    public function testALibraryWithItsOwnCopyKeepsIt(array $server): void
    {
        $install = $this->directory . '/install';
        $music = $this->folder('music');
        $result = $this->runInstaller(['--dir', $install, '--media', $music], $server);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString('Library music already has its own copy of the media, in /storage/media', $result['stdout']);
        self::assertStringNotContainsString('BAANDER_MEDIA_FOLDERS', (string) file_get_contents($install . '/.env'));
        self::assertStringNotContainsString('app:library:create', $this->log());
        self::assertStringNotContainsString('dst=/import', $this->log());
    }

    /** @return iterable<string, array{array<string,string>, bool, int}> */
    public static function imagesFromBeforeTheCheck(): iterable
    {
        yield 'both can be updated' => [['FAKE_OLD_IMAGES' => 'operator application', 'FAKE_PULL_UPDATES' => '1'], true, 2];
        yield 'the version has no newer image' => [['FAKE_OLD_IMAGES' => 'operator application'], false, 1];
        yield 'only the server\'s image is old' => [['FAKE_OLD_IMAGES' => 'application'], false, 1];
        yield 'images are never downloaded' => [['FAKE_OLD_IMAGES' => 'application', 'FAKE_PULL_UPDATES' => '1', 'BAANDER_PULL_IMAGES' => 'false'], false, 0];
        yield 'images that are not there yet' => [['FAKE_IMAGES' => 'none'], true, 2];
    }

    /** @param array<string,string> $images */
    #[DataProvider('imagesFromBeforeTheCheck')]
    public function testAnImageWithoutTheCheckIsUpdatedOnceOrRefused(array $images, bool $accepted, int $pulls): void
    {
        $install = $this->directory . '/install';
        $result = $this->runInstaller(['--dir', $install, '--media', $this->folder('music')], $images);

        self::assertSame($pulls, substr_count("\n" . $this->log(), "\npull --quiet "));
        self::assertSame($accepted, $result['status'] === 0, $result['stderr']);
        if (!$accepted) {
            self::assertStringContainsString('is too old to read a folder where it is. Update with a newer --version, or copy the media with --copy-media.' . "\nNothing was changed.\n", $result['stderr']);
            self::assertDirectoryDoesNotExist($install);
            self::assertStringNotContainsString('compose up', $this->log());
        }
    }

    /**
     * @return iterable<string, array{0:string, 1:list<string>, 2:array<string,string>, 3?:array{string,string,int,string}, 4?:string}>
     *         the reason, options, environment, the answer of the folder check, and the saved folders
     */
    public static function refusals(): iterable
    {
        yield 'no folder' => ['There is no folder DIR/missing. If it is on a drive or a network share, mount that first.', ['--media', 'DIR/missing'], []];
        yield 'a type that cannot be scanned' => ['Media type must be music, movie, tv_show, publication or book.', ['--media', 'DIR/music', '--media-type', 'podcast'], []];
        yield 'another type that cannot be scanned' => ['Media type must be music, movie, tv_show, publication or book.', ['--media', 'DIR/music', '--media-type', 'audiobook'], []];
        yield 'a name that is no slug' => ['Library slug must contain lowercase letters, digits and single hyphens.', ['--media', 'DIR/music', '--library-slug', 'My_Music'], []];
        yield 'one name for two folders' => ['DIR/music and DIR/other would both become the library music.', ['--media', 'DIR/music', '--media', 'DIR/other', '--library-slug', 'music'], []];
        yield 'a saved name for another folder' => ['The library kept already reads DIR/kept, and a library cannot move to another folder. Give DIR/music another name with --library-slug. If you no longer want the old folder, remove kept=DIR/kept from BAANDER_MEDIA_FOLDERS in DIR/install/.env.', ['--media', 'DIR/music', '--library-slug', 'kept'], []];
        yield 'saved folders that cannot be read' => ['Cannot read BAANDER_MEDIA_FOLDERS in DIR/install/.env. Write its value between single quotes', [], [], ['', '', 0, ''], '"kept=$FOLDER"'];
        yield 'a copy that only a running server can judge' => ["The media volume holds a copy of music, and this script cannot ask Bånder about it while Bånder is stopped. Start it first with: cd 'DIR/install' && docker compose up -d --wait\nNothing was changed.", ['--media', 'DIR/music'], ['FAKE_VOLUME_STATUS' => '0', 'FAKE_COPY' => 'music']];
        yield 'another name in the same directory' => ['DIR/install belongs to the installation baander. Leave out the name to change that one, or give films a directory of its own with --dir.', ['--name', 'films'], []];
        yield 'saved folders with one name twice' => ['Two media folders have the name kept. Give one of them another name.', [], [], ['', '', 0, ''], 'kept=/srv/a:kept=/srv/b'];
        yield 'saved text that is no folder' => ['"/srv/a" is not a media folder. Write its name and its path, for example music=/srv/music.', [], [], ['', '', 0, ''], '/srv/a'];
        yield 'a configuration of its own' => ['BAANDER_CONFIG_FILE names your own configuration. Write the folders in its mediaFolders instead', ['--media', 'DIR/music'], ['BAANDER_CONFIG_FILE' => '/etc/baander.json']];
        yield 'an image that cannot be downloaded' => ['Could not download ghcr.io/baander-app/baander-operator:latest.', ['--media', 'DIR/music'], ['FAKE_IMAGES' => 'application', 'FAKE_PULL_FAILS' => '1']];
        yield 'a daemon that lists no containers' => ['Cannot list the running containers.', ['--media', 'DIR/music'], ['FAKE_PS_FAILS' => '1']];
        yield 'a server that lists no libraries' => ['Could not read the library list of the running server.', ['--media', 'DIR/music'], ['FAKE_WEB' => 'web', 'FAKE_EXEC_FAILS' => '1']];
        yield 'the root' => ['/ is the whole computer, with its keys and passwords. Name the folder with your media, for example /srv/music.', ['--media', '/'], []];
        yield 'a system directory' => ['/etc belongs to the operating system.', ['--media', 'DIR/music', '--media', '/etc'], []];
        yield 'folders that overlap' => ['DIR/kept/live and DIR/kept overlap: one lies inside the other. Name only one of them.' . "\nIf you no longer want a saved folder, remove its entry from BAANDER_MEDIA_FOLDERS in DIR/install/.env.", ['--media', 'DIR/kept/live'], []];
        yield 'the installation directory' => ['DIR/install cannot be a media folder, because this installation of Bånder keeps its files in DIR/install.', ['--media', 'DIR/install'], []];
        yield 'an empty folder' => ['DIR/music is empty. Mount it.', ['--media', 'DIR/music'], [], ['mounted', 'music', 3, 'DIR/music is empty. Mount it.']];
        yield 'a saved folder that leads to a system directory' => ["DIR/kept leads to another folder. /etc belongs to the operating system.\nIf you no longer want this folder, remove kept=DIR/kept from BAANDER_MEDIA_FOLDERS in DIR/install/.env.", [], [], ['mounted', 'kept', 4, 'DIR/kept leads to another folder. /etc belongs to the operating system.']];
        yield 'a saved folder that cannot be kept read-only' => ['Docker or Linux on this computer is too old to keep a drive inside DIR/kept safe from changes.', [], [], ['mounted', 'kept', 125, 'docker: unexpected key \'bind-recursive\' in \'bind-recursive=readonly\'']];
        yield 'a folder that Docker cannot mount' => ['There is no folder DIR/music. If it is on a drive or a network share, mount that first, for example with: sudo mount -a', ['--media', 'DIR/music'], [], ['mounted', 'music', 125, 'docker: Error response from daemon: bind source path does not exist: DIR/music']];
        foreach (['GNU' => 124, 'BusyBox' => 143, 'a container that had to be killed' => 137] as $tool => $status) {
            yield 'a folder that does not answer, as told by ' . $tool => ['DIR/music does not answer. If it is on a network share, check that the computer that shares it is switched on', ['--media', 'DIR/music'], [], ['mounted', 'music', $status, '']];
        }
        yield 'a check that fails itself' => ['Could not check the media folders: out of memory', ['--media', 'DIR/music'], [], ['paths', '--docker', 137, 'out of memory']];
        yield 'a Compose file that is not there' => ['Compose file does not exist: DIR/no-compose.yml', ['--media', 'DIR/music'], ['BAANDER_COMPOSE_FILE' => 'DIR/no-compose.yml']];
    }

    /**
     * @param list<string> $options
     * @param array<string,string> $environment
     * @param array{string,string,int,string} $answer
     */
    #[DataProvider('refusals')]
    public function testARefusalLeavesTheInstallationAndTheServerAsTheyWere(string $reason, array $options, array $environment, array $answer = ['', '', 0, ''], string $saved = "'kept=DIR/kept'"): void
    {
        $install = $this->directory . '/install';
        $here = fn(string $text): string => str_replace('DIR', $this->directory, $text);
        foreach (['music', 'other', 'kept', 'kept/live'] as $name) {
            $this->folder($name);
        }
        mkdir($install, 0700);
        file_put_contents($install . '/docker-compose.yml', "services: {}\n");
        file_put_contents($install . '/.env', "BAANDER_NAME=baander\nBAANDER_MEDIA_FOLDERS=" . $here($saved) . "\n");
        chmod($install . '/.env', 0600);
        if ($answer[0] !== '') {
            $this->answerCheck($answer[0], $answer[1], $answer[2], $here($answer[3]));
        }
        $before = self::snapshot($install);

        $result = $this->runInstaller(['--dir', $install, ...array_map($here, $options)], array_map($here, $environment));

        self::assertSame(1, $result['status'], $result['stdout']);
        self::assertStringContainsString($here($reason), $result['stderr']);
        self::assertSame($before, self::snapshot($install));
        foreach (['compose up', 'compose stop', 'compose down', 'compose -p', 'app:library:create'] as $change) {
            self::assertStringNotContainsString($change, $this->log());
        }
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function savedFoldersInTrouble(): iterable
    {
        yield 'empty' => [3, '%s is empty. Mount it.', '%s is empty. Mount it.'];
        yield 'gone' => [125, 'docker: Error response from daemon: bind source path does not exist: %s', 'There is no folder %s.'];
        yield 'not answering' => [143, '', '%s does not answer.'];
    }

    #[DataProvider('savedFoldersInTrouble')]
    public function testASavedFolderThatIsMissingDoesNotHoldBackTheRest(int $status, string $answer, string $reason): void
    {
        $install = $this->directory . '/install';
        $kept = $this->folder('kept');
        $music = $this->folder('music');
        self::assertSame(0, $this->runInstaller(['--dir', $install, '--media', $kept])['status']);
        $this->answerCheck('mounted', 'kept', $status, str_replace('%s', $kept, $answer));

        // Its library is there already, or was never made.
        foreach ([['kept' => '/media/kept'], []] as $libraries) {
            $result = $this->runInstaller(['--dir', $install, '--media', $kept, '--media', $music], ['FAKE_WEB' => 'web', 'FAKE_LIBRARIES_JSON' => self::libraries($libraries)]);

            self::assertSame(0, $result['status'], $result['stderr']);
            self::assertStringContainsString('Bånder goes on without a folder for now, and its library keeps its titles: ' . str_replace('%s', $kept, $reason), $result['stdout']);
            self::assertStringContainsString("Bånder adds it again once it can be read. If you no longer want this folder, remove kept=$kept from BAANDER_MEDIA_FOLDERS in $install/.env.\n", $result['stdout']);
            self::assertStringContainsString("BAANDER_MEDIA_FOLDERS='kept=$kept:music=$music'\n", (string) file_get_contents($install . '/.env'));
            self::assertSame($libraries === [], str_contains($result['stdout'], 'The library kept cannot be created yet. Run this command again when Bånder can read ' . $kept));
        }
        self::assertSame(1, substr_count($this->log(), 'app:library:create kept '), 'Only the first run created it.');
        self::assertStringContainsString('app:library:create music /media/music', $this->log());
    }

    public function testASavedFolderThatHoldsMoreThanMediaIsNamedAndKept(): void
    {
        $install = $this->directory . '/install';
        $kept = $this->folder('kept');
        self::assertSame(0, $this->runInstaller(['--dir', $install, '--media', $kept])['status']);
        $this->answerCheck('mounted', 'kept', 0, $kept . ' holds private keys.');

        $result = $this->runInstaller(['--dir', $install]);
        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString('Bånder reads this folder, but look at what it holds: ' . $kept . ' holds private keys.', $result['stdout']);
        self::assertStringContainsString(' mounted --saved kept=' . $kept, $this->log());
    }

    /** @return array<string,string> */
    private function settings(string $install): array
    {
        return self::settingsOf((string) file_get_contents($install . '/.env'));
    }

    public function testALaterRunKeepsEverySettingItIsNotGiven(): void
    {
        $install = $this->directory . '/install';
        $first = $this->runInstaller([
            '--dir', $install, '--name', 'music', '--port', '9000', '--origin', 'https://music.baander.app', '--listen-address', '0.0.0.0', '--size', '32', '--capability', 'remux', '--version', '1.4',
        ], [
            'BAANDER_PULL_IMAGES' => 'false', 'BAANDER_HARDWARE_ACCELERATOR' => 'vaapi', 'BAANDER_HARDWARE_DEVICE' => '/dev/dri/renderD128', 'BAANDER_HARDWARE_GROUP' => '485',
            'BAANDER_GATEWAY_IMAGE' => 'registry.baander.app/gateway:own', 'BAANDER_ANNOUNCE_AS' => "Ada's room #1 for $5", 'DOCKER_SOCKET' => '/run/own docker.sock',
        ]);
        self::assertSame(0, $first['status'], $first['stderr']);
        file_put_contents($install . '/.env', "# My own proxy\nCOMPOSE_PROFILES=mine\n", FILE_APPEND);
        $before = (string) file_get_contents($install . '/.env');

        $second = $this->runInstaller(['--dir', $install], ['FAKE_USERS_JSON' => "[\n    {\n        \"email\": \"ada@baander.app\"\n    }\n]"]);
        self::assertSame(0, $second['status'], $second['stderr']);
        self::assertSame($before, (string) file_get_contents($install . '/.env'));
        self::assertStringContainsString('Bånder is running at https://music.baander.app', $second['stdout']);
        self::assertSame(1, substr_count($this->log(), 'app:user:create'), 'A later run makes no second administrator.');
        self::assertStringNotContainsString('Administrator:', $second['stdout']);

        // An option and the environment win over what is saved.
        $third = $this->runInstaller(['--dir', $install, '--name', 'music', '--size', '8', '--media', $this->folder('films')], ['BAANDER_VERSION' => '1.5']);
        self::assertSame(0, $third['status'], $third['stderr']);
        self::assertEquals(['BAANDER_SIZE' => '8', 'BAANDER_VERSION' => '1.5', 'BAANDER_MEDIA_FOLDERS' => "'films=" . $this->directory . "/films'", 'BAANDER_INSTALL_DIR' => $install], array_diff_assoc($this->settings($install), self::settingsOf($before)));
        self::assertStringContainsString('ghcr.io/baander-app/baander:1.5 ', $this->log());
    }

    /** @return array<string,string> */
    private static function settingsOf(string $env): array
    {
        $settings = [];
        foreach (explode("\n", trim($env)) as $line) {
            [$name, $value] = array_pad(explode('=', $line, 2), 2, '');
            $settings[$name] = $value;
        }

        return $settings;
    }

    /** @return iterable<string, array{string, string}> */
    public static function origins(): iterable
    {
        yield 'the default one' => ['', 'http://localhost:9000'];
        yield 'one with the port' => ['http://192.168.1.10:8080', 'http://192.168.1.10:9000'];
        yield 'one behind a proxy' => ['https://music.baander.app', 'https://music.baander.app'];
        yield 'one with another port' => ['https://music.baander.app:8443', 'https://music.baander.app:8443'];
    }

    #[DataProvider('origins')]
    public function testAnAddressWithTheOldPortFollowsANewOne(string $origin, string $expected): void
    {
        $install = $this->directory . '/install';
        self::assertSame(0, $this->runInstaller(['--dir', $install, ...($origin === '' ? [] : ['--origin', $origin])])['status']);
        self::assertSame(0, $this->runInstaller(['--dir', $install, '--port', '9000'])['status']);
        self::assertSame($expected, $this->settings($install)['BAANDER_ORIGIN']);
    }

    public function testSettingsWrittenByHandAreReadOrRefusedAndNeverGuessed(): void
    {
        $install = $this->directory . '/install';
        mkdir($install, 0700);
        file_put_contents($install . '/.env', "export BAANDER_NAME=\"music\"  \r\nBAANDER_SIZE=8\nBAANDER_SIZE='4'\n  BAANDER_VERSION=1.4\n");
        self::assertSame(0, $this->runInstaller(['--dir', $install])['status']);
        self::assertSame(['music', '4', '1.4'], array_map(fn(string $name): string => $this->settings($install)[$name], ['BAANDER_NAME', 'BAANDER_SIZE', 'BAANDER_VERSION']));

        foreach (['BAANDER_SIZE=${MEMORY}', 'BAANDER_ORIGIN=http://localhost:8080 # at home', 'BAANDER_VERSION="1.4'] as $line) {
            file_put_contents($install . '/.env', $line . "\n");
            $result = $this->runInstaller(['--dir', $install]);
            self::assertSame(1, $result['status']);
            self::assertStringContainsString('Cannot read ' . strstr($line, '=', true) . ' in ' . $install . '/.env. Write its value between single quotes', $result['stderr']);
            self::assertSame($line . "\n", (string) file_get_contents($install . '/.env'));
        }
    }

    public function testAConfigurationOfItsOwnStaysTheOneInUse(): void
    {
        $install = $this->directory . '/install';
        self::assertSame(0, $this->runInstaller(['--dir', $install], ['BAANDER_CONFIG_FILE' => '/state/own.json'])['status']);
        $result = $this->runInstaller(['--dir', $install, '--media', $this->folder('music')]);
        self::assertSame(1, $result['status']);
        self::assertStringContainsString('BAANDER_CONFIG_FILE names your own configuration.', $result['stderr']);
        self::assertSame('/state/own.json', $this->settings($install)['BAANDER_CONFIG_FILE']);
    }

    public function testATildeMeansTheHomeDirectory(): void
    {
        $music = $this->folder('home/Music');
        foreach ([['--media=~/Music'], ['--media', '~/Music']] as $number => $options) {
            $result = $this->runInstaller(['--dir=~/baander' . $number, ...$options], ['HOME' => $this->directory . '/home']);
            self::assertSame(0, $result['status'], $result['stderr']);
            self::assertSame("'music=$music'", $this->settings($this->directory . '/home/baander' . $number)['BAANDER_MEDIA_FOLDERS']);
        }
    }

    /** Alpine and other small systems have BusyBox, whose tools know no long options. */
    public function testTheInstallerNeedsNoGnuTools(): void
    {
        $this->writeExecutable('realpath', "#!/usr/bin/env bash\necho 'realpath: not used' >&2\nexit 1\n");
        $this->writeExecutable('timeout', <<<'SH'
#!/usr/bin/env bash
[[ $1 == -k && $2 =~ ^[0-9]+$ && $3 =~ ^[0-9]+$ ]] || { echo "timeout: unrecognized option: $1" >&2; exit 1; }
shift 3
exec "$@"
SH);
        mkdir($this->directory . '/real/below', 0700, true);
        symlink($this->directory . '/real', $this->directory . '/link');
        foreach (['link/below' => 'real/below', 'link/new/deeper' => 'real/new/deeper'] as $given => $resolved) {
            $result = $this->runInstaller(['--dir', $this->directory . '/' . $given, '--media', is_dir($this->directory . '/music') ? $this->directory . '/music' : $this->folder('music')]);
            self::assertSame(0, $result['status'], $result['stderr']);
            self::assertStringContainsString('  Install directory: ' . $this->directory . '/' . $resolved . "\n", $result['stdout']);
            self::assertFileExists($this->directory . '/' . $resolved . '/.env');
        }
    }

    public function testADownloadThatFailsLeavesTheInstallationAsItWas(): void
    {
        $install = $this->directory . '/install';
        mkdir($install, 0700);
        file_put_contents($install . '/docker-compose.yml', "services: {}\n");
        file_put_contents($install . '/.env', "BAANDER_NAME=baander\n");
        $contents = static fn(): array => array_column(self::snapshot($install), 2);
        $before = $contents();
        $this->writeExecutable('curl', "#!/usr/bin/env bash\nexit 22\n");

        $result = $this->runPipedInstaller(['--dir', $install, '--media', $this->folder('music')]);

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('Could not download the Compose file', $result['stderr']);
        self::assertSame($before, $contents(), 'Nothing else is left either.');
        self::assertStringNotContainsString('compose up', $this->log());
    }

    /** Compose would take an exported list over the one in .env. */
    public function testAListInTheCallersEnvironmentIsNotUsed(): void
    {
        $install = $this->directory . '/install';
        $result = $this->runInstaller(['--dir', $install, '--media', $this->folder('music')], ['BAANDER_MEDIA_FOLDERS' => 'etc=/etc']);
        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringNotContainsString('/etc', (string) file_get_contents($install . '/.env'));
        self::assertStringContainsString("folders in the environment of Compose: none\n", $this->log());
    }

    public function testInvalidPortStopsBeforeTouchingDockerOrTheInstallDirectory(): void
    {
        $install = $this->directory . '/install';
        $result = $this->runInstaller(['--dir', $install, '--port', '70000']);
        self::assertNotSame(0, $result['status']);
        self::assertStringContainsString('TCP port', $result['stderr']);
        self::assertFileDoesNotExist($this->directory . '/docker.log');
        self::assertDirectoryDoesNotExist($install);
    }
}
