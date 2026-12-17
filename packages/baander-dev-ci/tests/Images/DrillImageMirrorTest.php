<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Images;

use Baander\Configuration\Images\ImageCatalog;
use Baander\Configuration\Images\ImageSelection;
use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\DevCi\Images\DrillImageMirror;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DrillImageMirrorTest extends TestCase
{
    private const string REGISTRY = 'ghcr.io/baander-app';
    private const string CLI = 'registry.baander.app/fixtures/cli:1.0@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string REDIS = 'registry.baander.app/fixtures/redis:7.4@sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string MAIL = 'registry.baander.app/fixtures/mail:2.0@sha256:cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const string PHP = 'registry.baander.app/fixtures/php:1.0-zts@sha256:ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff';
    private const string PROXY = 'registry.baander.app/fixtures/proxy-base:1.0@sha256:dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';
    private const string OTHER = 'sha256:eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

    private string $work;
    private EngineExecutor $executor;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/baander-drill-image-mirror-' . bin2hex(random_bytes(6));
        mkdir($this->work, 0700, true);
        file_put_contents($this->work . '/docker', '#!' . PHP_BINARY . "\n" . self::DOCKER);
        chmod($this->work . '/docker', 0700);
        $this->registry([]);
        $this->executor = new EngineExecutor(new ExecutionContext(getenv()));
    }

    protected function tearDown(): void
    {
        $this->executor->close();
        foreach (array_diff((array) scandir($this->work), ['.', '..']) as $entry) {
            unlink($this->work . '/' . $entry);
        }
        rmdir($this->work);
    }

    #[DataProvider('referenceProvider')]
    public function testAMirrorReferenceKeepsTheSourcesTagAndDigestUnderAFlatName(string $source, string $mirror): void
    {
        self::assertSame($mirror, DrillImageMirror::mirrorReference(self::REGISTRY, $source));
    }

    /** @return iterable<string, array{string, string}> */
    public static function referenceProvider(): iterable
    {
        yield 'registry, path, tag and digest' => [self::CLI, self::REGISTRY . '/mirror-fixtures-cli:1.0@sha256:' . str_repeat('a', 64)];
        yield 'digest without a tag' => ['registry.baander.app/fixtures/cli@sha256:' . str_repeat('a', 64), self::REGISTRY . '/mirror-fixtures-cli@sha256:' . str_repeat('a', 64)];
        yield 'registry with a port' => ['registry.baander.app:5000/cli:1.0@sha256:' . str_repeat('a', 64), self::REGISTRY . '/mirror-cli:1.0@sha256:' . str_repeat('a', 64)];
        yield 'default registry' => ['fixtures/cli:1.0@sha256:' . str_repeat('a', 64), self::REGISTRY . '/mirror-fixtures-cli:1.0@sha256:' . str_repeat('a', 64)];
        yield 'single name' => ['cli:1.0@sha256:' . str_repeat('a', 64), self::REGISTRY . '/mirror-cli:1.0@sha256:' . str_repeat('a', 64)];
    }

    public function testAReferenceWithoutADigestHasNoMirror(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DrillImageMirror::mirrorReference(self::REGISTRY, 'registry.baander.app/fixtures/cli:1.0');
    }

    public function testTheSourcesAreTheDrillRolesAndTheBaseOfEachProxyStage(): void
    {
        $dockerfile = "ARG SWOOLE_VERSION=6.2.4\n\nFROM " . self::PHP . " AS php\nRUN true\n\nFROM php AS build\nRUN true\n\nFROM " . self::PROXY . " AS proxy\nCOPY --from=build /usr/local /usr/local\n";

        self::assertSame([
            'BAANDER_TEST_DOCKER_CLI_IMAGE' => self::CLI,
            'BAANDER_TEST_REDIS_IMAGE' => self::REDIS,
            'BAANDER_TEST_MAILPIT_IMAGE' => self::MAIL,
            'BAANDER_CI_PROXY_PHP_CONTEXT' => self::PHP,
            'BAANDER_CI_PROXY_BASE_CONTEXT' => self::PROXY,
        ], $this->sources($dockerfile));
    }

    #[DataProvider('unsupportedProxyDockerfileProvider')]
    public function testAProxyBaseWithoutAContextVariableFailsTheSources(string $dockerfile, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        $this->sources($dockerfile);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsupportedProxyDockerfileProvider(): iterable
    {
        $stages = 'FROM ' . self::PHP . " AS php\nFROM " . self::PROXY . " AS proxy\n";
        yield 'an unnamed stage' => ['FROM ' . self::PROXY . "\n", 'without a build context variable'];
        yield 'a third base' => [$stages . 'FROM registry.baander.app/fixtures/tools:1.0@sha256:' . str_repeat('a', 64) . " AS tools\n", 'without a build context variable'];
        yield 'a final stage from a stage' => ['FROM ' . self::PHP . " AS php\nFROM php AS proxy\n", 'must start its proxy stage'];
        yield 'a platform flag' => ['FROM --platform=linux/amd64 ' . self::PHP . " AS php\nFROM " . self::PROXY . " AS proxy\n", 'more than an image and a stage'];
    }

    public function testTheRepositorysDrillImagesAreAllPinnedByDigest(): void
    {
        $root = dirname(__DIR__, 4);
        $sources = DrillImageMirror::sources(ToolingConfiguration::resolve()->images, $root);

        self::assertSame(['BAANDER_TEST_DOCKER_CLI_IMAGE', 'BAANDER_TEST_REDIS_IMAGE', 'BAANDER_TEST_MAILPIT_IMAGE', 'BAANDER_CI_PROXY_PHP_CONTEXT', 'BAANDER_CI_PROXY_BASE_CONTEXT'], array_keys($sources));
        foreach ($sources as $source) {
            self::assertStringStartsWith(self::REGISTRY . '/mirror-', DrillImageMirror::mirrorReference(self::REGISTRY, $source));
        }
    }

    public function testSelectionNamesEachCopyThatHoldsTheSourceDigestAndWarnsForTheRest(): void
    {
        $this->registry([
            $this->mirror(self::CLI) => self::digest(self::CLI),
            $this->mirror(self::MAIL) => self::OTHER,
            $this->mirror(self::PHP) => self::digest(self::PHP),
            $this->mirror(self::PROXY) => self::digest(self::PROXY),
        ]);
        $warnings = [];

        $lines = $this->subject()->select(self::collect($warnings));

        self::assertSame([
            'BAANDER_TEST_DOCKER_CLI_IMAGE=' . $this->mirror(self::CLI),
            'BAANDER_CI_PROXY_PHP_CONTEXT=' . self::PHP . '=docker-image://' . $this->mirror(self::PHP),
            'BAANDER_CI_PROXY_BASE_CONTEXT=' . self::PROXY . '=docker-image://' . $this->mirror(self::PROXY),
        ], $lines);
        self::assertCount(2, $warnings);
        self::assertStringContainsString(self::REDIS, $warnings[0]);
        self::assertStringContainsString('not found', $warnings[0]);
        self::assertStringContainsString(self::MAIL, $warnings[1]);
        self::assertStringContainsString(self::OTHER, $warnings[1]);
        self::assertSame([], preg_grep('/ create /', $this->calls()), 'Selection only reads the registry');
    }

    public function testCopyCreatesOnlyTheMissingCopiesAndChecksTheirDigestByTag(): void
    {
        $this->registry([$this->mirror(self::CLI) => self::digest(self::CLI)]);
        $warnings = [];

        $lines = $this->subject()->copy(self::collect($warnings));

        self::assertSame([], $warnings);
        self::assertCount(5, $lines);
        self::assertStringContainsString($this->mirror(self::CLI), $lines[0]);
        $creates = array_values(preg_grep('/ create /', $this->calls()));
        self::assertSame([
            'buildx imagetools create --tag ' . self::tag($this->mirror(self::REDIS)) . ' ' . self::REDIS,
            'buildx imagetools create --tag ' . self::tag($this->mirror(self::MAIL)) . ' ' . self::MAIL,
            'buildx imagetools create --tag ' . self::tag($this->mirror(self::PHP)) . ' ' . self::PHP,
            'buildx imagetools create --tag ' . self::tag($this->mirror(self::PROXY)) . ' ' . self::PROXY,
        ], $creates);
        self::assertContains('buildx imagetools inspect ' . self::tag($this->mirror(self::REDIS)) . ' --format {{json .Manifest}}', $this->calls(), 'The copy reads its digest back through the tag');
        self::assertCount(5, $this->subject()->select(self::collect($warnings)));
        self::assertSame([], $warnings);
    }

    public function testACopyThatFailsOrChangesTheDigestWarnsAndIsNotSelected(): void
    {
        touch($this->work . '/create-fails');
        $warnings = [];
        self::assertSame([], $this->subject()->copy(self::collect($warnings)));
        self::assertCount(5, $warnings);
        self::assertStringContainsString(self::CLI, $warnings[0]);
        self::assertStringContainsString('429 Too Many Requests', $warnings[0]);

        unlink($this->work . '/create-fails');
        file_put_contents($this->work . '/create-digest', self::OTHER);
        $warnings = [];
        self::assertSame([], $this->subject()->copy(self::collect($warnings)));
        self::assertCount(5, $warnings);
        self::assertStringContainsString(self::OTHER, $warnings[0]);
        self::assertStringContainsString(self::digest(self::CLI), $warnings[0]);

        $warnings = [];
        self::assertSame([], $this->subject()->select(self::collect($warnings)));
        self::assertCount(5, $warnings);
    }

    public function testACopyThatOutlastsItsTimeoutWarnsAndTheOtherImagesAreCopied(): void
    {
        file_put_contents($this->work . '/create-stalls', self::REDIS);
        $warnings = [];

        $lines = $this->subject(timeout: 3)->copy(self::collect($warnings));

        self::assertCount(4, $lines);
        self::assertCount(1, $warnings);
        self::assertStringContainsString(self::REDIS, $warnings[0]);
        self::assertStringContainsString('timed out', $warnings[0]);
    }

    public function testTheScriptExitsZeroWithWarningsAndWritesOnlyEnvironmentLinesToStandardOutput(): void
    {
        $this->registry([
            $this->mirror(self::CLI) => self::digest(self::CLI),
            $this->mirror(self::REDIS) => self::digest(self::REDIS),
            $this->mirror(self::MAIL) => self::digest(self::MAIL),
        ]);

        $select = $this->script(['select', self::REGISTRY]);
        self::assertSame(0, $select->exitCode, $select->stderr);
        $selected = explode("\n", rtrim($select->stdout, "\n"));
        self::assertSame(
            [
                'BAANDER_TEST_DOCKER_CLI_IMAGE=' . $this->mirror(self::CLI),
                'BAANDER_TEST_REDIS_IMAGE=' . $this->mirror(self::REDIS),
                'BAANDER_TEST_MAILPIT_IMAGE=' . $this->mirror(self::MAIL),
            ],
            $selected,
            'The repository proxy bases have no copies in the fake registry',
        );
        self::assertMatchesRegularExpression('/^::warning::.*not found/m', $select->stderr);

        touch($this->work . '/create-fails');
        $copy = $this->script(['copy', self::REGISTRY]);
        self::assertSame(0, $copy->exitCode, $copy->stderr);
        self::assertMatchesRegularExpression('/^::warning::.*429 Too Many Requests/m', $copy->stderr);

        $unreachable = $this->script(['select', self::REGISTRY], ['BAANDER_DOCKER_EXECUTABLE' => $this->work . '/missing-docker']);
        self::assertSame(0, $unreachable->exitCode, $unreachable->stderr);
        self::assertSame('', $unreachable->stdout);
        self::assertStringStartsWith('::warning::', $unreachable->stderr);

        self::assertSame(2, $this->script(['publish', self::REGISTRY])->exitCode);
    }

    public function testPhpMessagesGoToStandardErrorSoTheyCannotReachTheEnvironmentFile(): void
    {
        $this->registry([$this->mirror(self::CLI) => self::digest(self::CLI)]);
        file_put_contents($this->work . '/notice.php', "<?php register_shutdown_function(static fn() => trigger_error('PHP notice probe', E_USER_WARNING));\n");

        $select = $this->script(['select', self::REGISTRY], php: ['-d', 'display_errors=1', '-d', 'error_reporting=-1', '-d', 'auto_prepend_file=' . $this->work . '/notice.php']);

        self::assertSame(0, $select->exitCode, $select->stderr);
        self::assertSame('BAANDER_TEST_DOCKER_CLI_IMAGE=' . $this->mirror(self::CLI) . "\n", $select->stdout);
        self::assertStringContainsString('PHP notice probe', $select->stderr);
    }

    /** @return array<string,string> */
    private function sources(string $dockerfile): array
    {
        mkdir($this->work . '/root/docker/nginx', 0700, true);
        file_put_contents($this->work . '/root/docker/nginx/Dockerfile.test', $dockerfile);
        $images = new ImageCatalog([
            'operatorHelper' => new ImageSelection(self::CLI, ['docker-cli']),
            'fixtureRedis' => new ImageSelection(self::REDIS, ['redis']),
            'mailpit' => new ImageSelection(self::MAIL, ['smtp']),
            'developmentRedis' => new ImageSelection('registry.baander.app/fixtures/other:1.0', ['redis']),
        ]);
        try {
            return DrillImageMirror::sources($images, $this->work . '/root');
        } finally {
            unlink($this->work . '/root/docker/nginx/Dockerfile.test');
            rmdir($this->work . '/root/docker/nginx');
            rmdir($this->work . '/root/docker');
            rmdir($this->work . '/root');
        }
    }

    private function subject(float $timeout = 30): DrillImageMirror
    {
        return new DrillImageMirror(
            new Client($this->executor, new Target($this->work . '/docker', 'unix:///fixture.sock', 'fixture', null, null), []),
            self::REGISTRY,
            [
                'BAANDER_TEST_DOCKER_CLI_IMAGE' => self::CLI,
                'BAANDER_TEST_REDIS_IMAGE' => self::REDIS,
                'BAANDER_TEST_MAILPIT_IMAGE' => self::MAIL,
                'BAANDER_CI_PROXY_PHP_CONTEXT' => self::PHP,
                'BAANDER_CI_PROXY_BASE_CONTEXT' => self::PROXY,
            ],
            $timeout,
        );
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @param list<string> $php the PHP binary's own options
     */
    private function script(array $arguments, array $environment = [], array $php = []): ProcessResult
    {
        return $this->executor->run(new ProcessSpec(
            argv: [PHP_BINARY, ...$php, dirname(__DIR__, 4) . '/scripts/ci-image-mirror.php', ...$arguments],
            cwd: $this->work,
            environment: [
                'PATH' => (string) getenv('PATH'),
                'CI' => 'true',
                'BAANDER_DOCKER_EXECUTABLE' => $this->work . '/docker',
                'DOCKER_HOST' => 'unix:///fixture.sock',
                'BAANDER_TEST_DOCKER_CLI_IMAGE' => self::CLI,
                'BAANDER_TEST_REDIS_IMAGE' => self::REDIS,
                'BAANDER_TEST_MAILPIT_IMAGE' => self::MAIL,
                ...$environment,
            ],
            timeout: 60,
            replaceEnvironment: true,
        ), new CompletionPolicy(null));
    }

    /**
     * @param list<string> $warnings
     * @return \Closure(string): void
     */
    private static function collect(array &$warnings): \Closure
    {
        return static function (string $warning) use (&$warnings): void {
            $warnings[] = $warning;
        };
    }

    private function mirror(string $source): string
    {
        return DrillImageMirror::mirrorReference(self::REGISTRY, $source);
    }

    private static function tag(string $reference): string
    {
        return strstr($reference, '@', true) ?: $reference;
    }

    private static function digest(string $reference): string
    {
        return substr($reference, strpos($reference, '@') + 1);
    }

    /** @param array<string, string> $manifests */
    private function registry(array $manifests): void
    {
        file_put_contents($this->work . '/registry.json', json_encode((object) $manifests, JSON_THROW_ON_ERROR));
    }

    /** @return list<string> */
    private function calls(): array
    {
        return is_file($this->work . '/calls.log') ? file($this->work . '/calls.log', FILE_IGNORE_NEW_LINES) ?: [] : [];
    }

    private const string DOCKER = <<<'PHP'
        <?php

        declare(strict_types=1);

        $state = __DIR__ . '/registry.json';
        $arguments = array_slice($argv, 1);
        if (($arguments[0] ?? null) === '--host') {
            $arguments = array_slice($arguments, 2);
        }
        file_put_contents(__DIR__ . '/calls.log', implode(' ', $arguments) . "\n", FILE_APPEND);
        $registry = json_decode((string) file_get_contents($state), true, flags: JSON_THROW_ON_ERROR);
        if ($arguments === ['info', '--format', '{{json .}}']) {
            echo '{"ID":"fixture"}';
            exit(0);
        }
        if (array_slice($arguments, 0, 3) === ['buildx', 'imagetools', 'inspect'] && array_slice($arguments, 4) === ['--format', '{{json .Manifest}}']) {
            $digest = $registry[$arguments[3]] ?? null;
            if ($digest === null) {
                fwrite(STDERR, 'ERROR: ' . $arguments[3] . ": not found\n");
                exit(1);
            }
            echo json_encode(['mediaType' => 'application/vnd.oci.image.index.v1+json', 'digest' => $digest]);
            exit(0);
        }
        if (array_slice($arguments, 0, 4) === ['buildx', 'imagetools', 'create', '--tag'] && count($arguments) === 6) {
            if (is_file(__DIR__ . '/create-stalls') && file_get_contents(__DIR__ . '/create-stalls') === $arguments[5]) {
                sleep(20);
            }
            if (is_file(__DIR__ . '/create-fails')) {
                fwrite(STDERR, "ERROR: failed to copy: 429 Too Many Requests\n");
                exit(1);
            }
            $digest = is_file(__DIR__ . '/create-digest')
                ? trim((string) file_get_contents(__DIR__ . '/create-digest'))
                : substr($arguments[5], strpos($arguments[5], '@') + 1);
            $registry[$arguments[4]] = $digest;
            $registry[$arguments[4] . '@' . $digest] = $digest;
            file_put_contents($state, json_encode($registry, JSON_THROW_ON_ERROR));
            exit(0);
        }
        fwrite(STDERR, 'Unexpected Docker call: ' . implode(' ', $arguments) . "\n");
        exit(2);
        PHP;
}
