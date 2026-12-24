<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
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
printf '%s\n' "$*" >> "$DOCKER_LOG"
if [[ ${1:-} == info ]]; then
    printf '%s\n' '["name=seccomp,profile=builtin"]'
    exit 0
fi
if [[ ${1:-} == run ]]; then
    exit 0
fi
if [[ ${1:-} == compose && ${2:-} == version ]]; then
    echo 'Docker Compose version v2.40.0'
    exit 0
fi
if [[ ${1:-} == compose ]]; then
    case " $* " in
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

    public function testCreatesTheDeploymentAdminAndMediaLibraryFromOneCommand(): void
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
            ['--dir', $install, '--admin-email', 'admin@baander.test', '--admin-password', 'a-supplied-password'],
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
        self::assertStringContainsString('compose up -d --wait', (string) file_get_contents($this->directory . '/docker.log'));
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
