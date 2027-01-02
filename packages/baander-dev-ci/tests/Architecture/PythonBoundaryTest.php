<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class PythonBoundaryTest extends TestCase
{
    private const string SELF = 'packages/baander-dev-ci/tests/Architecture/PythonBoundaryTest.php';

    private const array ROOT_FILES = ['Makefile', 'Dockerfile', 'relay/CMakeLists.txt'];

    private const array DIRECTORIES = [
        'scripts',
        'tests/Fixtures',
        'relay/tests',
        'relay/tools',
        'relay/docker',
        'docker',
        '.github/workflows',
        '.github/actions',
        '.agents/skills/prose-fix/scripts',
    ];

    private const array SUBJECTS = [
        'relay/backup/registry_backup.py',
        'relay/tools/issue_enrollment.py',
    ];

    private const array SUBJECT_CALLERS = [
        'relay/CMakeLists.txt',
        'relay/docker/backup.Dockerfile',
        'relay/docker/backup.compose.yml',
        'relay/docker/qualification.Dockerfile',
        'relay/tests/run_backup_cadence_contract.php',
        'relay/tests/run_backup_contract.php',
        'relay/tests/run_backup_fault_contract.php',
        'relay/tests/run_backup_qualification.php',
        'relay/tests/test_backup.php',
        'relay/tests/test_issue_enrollment.php',
        'packages/baander-dev-registry/src/ContainerQualification.php',
        'packages/baander-dev-registry/src/QualificationRunner.php',
        'packages/baander-dev-registry/tests/BackupContractTest.php',
        'packages/baander-dev-registry/tests/EnrollmentIssuerTest.php',
        'packages/baander-dev-registry/tests/RegistryContainerWorkflowTest.php',
        '.github/workflows/ci.yaml',
        '.github/workflows/registry-nightly.yaml',
    ];

    /**
     * Python that no image or CI job runs, exempt by file or by directory prefix (trailing
     * slash), with the reason it stays Python.
     */
    private const array HAND_RUN = [
        'packages/baander-disc-runtime/tests/bluray_fixture_check.py' => 'Its fixtures need tsMuxeR, Disc Forge Studio, '
            . 'HD Cookbook sources and a libbluray BD-J JAR that no image or CI job has, so a port could not be run.',
        'packages/baander-audio-core/bench/' => 'The codec comparison harness behind docs/codec-comparison.md, '
            . 'run by hand against reference encoders.',
        'packages/baander-audio-core/tools/cldfb_design.py' => 'Designs the CLDFB prototype windows in src/qmf_ld.cpp; run by hand.',
    ];

    private const array HAND_RUN_CALLERS = [
        'packages/baander-disc-runtime/Makefile',
    ];

    private const array RUNTIME_ASSERTIONS = [
        'docker/runner/tooling-test.Dockerfile',
    ];

    /**
     * The native build of the Qt client's media prefix (FFmpeg, libplacebo and libmpv) and its check.
     * They run in macOS and Windows jobs, which set up Python, as Meson needs it, but no PHP tooling.
     */
    private const array MEDIA_PREFIX = [
        'docker/ffmpeg/build-qt-media-native.py',
        'docker/ffmpeg/qt-media-check.py',
    ];

    private const array MEDIA_PREFIX_CALLERS = [
        'docker/ffmpeg/qt-media-check.sh',
        '.github/workflows/qt-media-cross.yaml',
        '.github/workflows/qt-packages.yaml',
    ];

    private const array UPSTREAM_PYTHON = [
        'Dockerfile' => 'Distribution Supervisor and upstream TSDuck build tools',
        'docker/runner/Dockerfile' => 'Upstream Emscripten SDK',
        'docker/ffmpeg/Dockerfile' => 'Upstream Meson and FFmpeg build tooling',
        'docker/postgres/Dockerfile' => 'Application PL/Python extension and its dependencies',
        'packages/tsduck-php-ffi/src/FFI/Symbols.php' => 'Its C declarations name the TSDuck Python binding sources they mirror',
    ];

    public function testWorkflowSourcesContainNoPythonHarnesses(): void
    {
        $root = dirname(__DIR__, 4);
        $violations = [];
        foreach (self::workflowFiles($root) as $file) {
            // Before the read: an ignored build output can be larger than the memory limit.
            if (!self::isWorkflow($file) || !is_file($root . '/' . $file)) {
                continue;
            }
            $reason = self::check($file, (string) file_get_contents($root . '/' . $file));
            if ($reason !== null) {
                $violations[] = $file . ': ' . $reason;
            }
        }
        self::assertSame([], $violations, implode("\n", $violations));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function forbiddenHarnesses(): iterable
    {
        yield 'Python module' => ['scripts/check.py', 'print("ready")', false];
        yield 'Renamed launcher' => ['scripts/check.sh', "#!/usr/bin/env python3\nprint('ready')", false];
        yield 'Shell heredoc' => ['scripts/check.sh', "python3 - <<'PY'\nimport json\nPY\n", false];
        yield 'PHP-generated launcher' => ['scripts/check.php', '<?php $body = "#!/usr/bin/env python3\\n";', false];
        yield 'Inline bridge inside subject caller' => ['relay/tests/test_backup.php', '<?php $argv = ["python3", "-c", "import backup"];', true];
        yield 'Old unittest inside subject CI job' => ['.github/workflows/ci.yaml', 'run: python3 -m unittest discover', true];
    }

    #[DataProvider('forbiddenHarnesses')]
    public function testBoundaryRejectsInlineGeneratedAndRenamedHarnesses(string $path, string $source, bool $subjectCaller): void
    {
        self::assertNotNull(self::violation($path, $source, $subjectCaller));
    }

    public function testExplicitProductRuntimeRemainsAllowed(): void
    {
        self::assertNull(self::violation(
            'relay/tests/test_backup.php',
            '<?php $argv = ["python3", "relay/backup/registry_backup.py", "once"];',
            true,
        ));
    }

    /** @return iterable<string, array{string, string}> */
    public static function packageViolations(): iterable
    {
        yield 'Python in a package outside the baander- prefix' => ['packages/widget/tools/run.py', 'print("ready")'];
        yield 'Makefile of another package' => ['packages/dsp/fft2048/Makefile', "test:\n\tpython3 check.py\n"];
        yield 'Inline Python in the disc-runtime Makefile' => ['packages/baander-disc-runtime/Makefile', "check:\n\tpython3 -c 'print(1)'\n"];
        yield 'Other Python in the disc runtime' => ['packages/baander-disc-runtime/tests/menu_check.py', 'print("ready")'];
        yield 'Python elsewhere in audio-core' => ['packages/baander-audio-core/src/encode.py', 'print("ready")'];
        yield 'Other Python in audio-core tools' => ['packages/baander-audio-core/tools/fuzz/run.py', 'print("ready")'];
        yield 'Audio-core FLAC test script' => ['packages/baander-audio-core/tests/flac-reference.sh', 'python3 -c "print(1)"'];
        yield 'Other Python in the FFmpeg image sources' => ['docker/ffmpeg/tools/probe.py', 'print("ready")'];
        yield 'Python in the image media prefix build' => ['docker/ffmpeg/qt-media-build.sh', "python3 - \"\$PREFIX\" <<'PY'\nimport re\nPY\n"];
        yield 'Inline Python in the native build workflow' => ['.github/workflows/qt-media-cross.yaml', 'run: python3 -c "print(1)"'];
        yield 'Inline Python in an upstream reference' => ['packages/tsduck-php-ffi/src/FFI/Symbols.php', '<?php $argv = ["python3", "-c", "import tsduck"];'];
    }

    #[DataProvider('packageViolations')]
    public function testEveryPackageIsScanned(string $path, string $source): void
    {
        self::assertNotNull(self::check($path, $source));
    }

    /** @return iterable<string, array{string, string}> */
    public static function handRunExceptions(): iterable
    {
        yield 'Disc fixture check' => ['packages/baander-disc-runtime/tests/bluray_fixture_check.py', 'print("ready")'];
        yield 'Disc fixture check rule' => [
            'packages/baander-disc-runtime/Makefile',
            "bluray-fixture-check:\n\tpython3 tests/bluray_fixture_check.py \"\$(MENU_OUTPUT)-fixture\" \"\$(BLURAY_FIXTURES)\"\n",
        ];
        yield 'Audio-core benchmark' => ['packages/baander-audio-core/bench/bench.py', 'print("ready")'];
        yield 'Audio-core benchmark runner' => ['packages/baander-audio-core/bench/corpus.sh', 'python3 -c "print(1)"'];
        yield 'Audio-core research tool' => ['packages/baander-audio-core/tools/cldfb_design.py', 'print("ready")'];
    }

    #[DataProvider('handRunExceptions')]
    public function testOnlyHandRunToolsAreExempt(string $path, string $source): void
    {
        self::assertNull(self::check($path, $source));
    }

    /** @return iterable<string, array{string, string}> */
    public static function mediaPrefixExceptions(): iterable
    {
        yield 'Native media build' => ['docker/ffmpeg/build-qt-media-native.py', 'print("ready")'];
        yield 'Media prefix check' => ['docker/ffmpeg/qt-media-check.py', 'print("ready")'];
        yield 'Check wrapper' => ['docker/ffmpeg/qt-media-check.sh', 'exec "$python" "$script_dir/qt-media-check.py" "$@"'];
        yield 'Native build workflow' => ['.github/workflows/qt-media-cross.yaml', 'run: python3 docker/ffmpeg/build-qt-media-native.py --prefix out'];
    }

    #[DataProvider('mediaPrefixExceptions')]
    public function testTheNativeMediaPrefixBuildIsExempt(string $path, string $source): void
    {
        self::assertNull(self::check($path, $source));
    }

    /** @return iterable<string> */
    private static function workflowFiles(string $root): iterable
    {
        yield from self::ROOT_FILES;
        $packages = glob($root . '/packages/*', GLOB_ONLYDIR) ?: [];
        $directories = [
            ...self::DIRECTORIES,
            ...array_map(static fn(string $package): string => substr($package, strlen($root) + 1), $packages),
        ];
        foreach ($directories as $directory) {
            if (is_link($root . '/' . $directory)) {
                continue;
            }
            $files = new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS),
                static fn(SplFileInfo $file): bool => !$file->isLink()
                    && !in_array($file->getFilename(), ['vendor', 'node_modules', '.git', '__pycache__'], true),
            );
            foreach (new RecursiveIteratorIterator($files) as $file) {
                if ($file->isFile()) {
                    yield substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
    }

    private static function check(string $path, string $source): ?string
    {
        if (!self::isWorkflow($path) || self::isExempt($path)) {
            return null;
        }

        return self::violation($path, $source, self::runsPythonExplicitly($path));
    }

    private static function isWorkflow(string $path): bool
    {
        if (in_array($path, self::ROOT_FILES, true)) {
            return true;
        }
        if (str_starts_with($path, 'packages/') && basename($path) === 'Makefile') {
            return true;
        }
        $prefixes = [
            ...array_map(static fn(string $directory): string => $directory . '/', self::DIRECTORIES),
            'packages/',
        ];

        return array_any($prefixes, static fn(string $prefix): bool => str_starts_with($path, $prefix))
            && (preg_match('/\.(?:php|py|sh|ya?ml)$/D', $path) === 1
                || str_contains(basename($path), 'Dockerfile'));
    }

    private static function isExempt(string $path): bool
    {
        return $path === self::SELF
            || in_array($path, self::SUBJECTS, true)
            || in_array($path, self::MEDIA_PREFIX, true)
            || array_any(
                array_keys(self::HAND_RUN),
                static fn(string $exempt): bool => $path === $exempt
                    || (str_ends_with($exempt, '/') && str_starts_with($path, $exempt)),
            );
    }

    private static function runsPythonExplicitly(string $path): bool
    {
        return in_array($path, self::SUBJECT_CALLERS, true)
            || in_array($path, self::HAND_RUN_CALLERS, true)
            || in_array($path, self::MEDIA_PREFIX_CALLERS, true)
            || in_array($path, self::RUNTIME_ASSERTIONS, true)
            || isset(self::UPSTREAM_PYTHON[$path]);
    }

    private static function violation(string $path, string $source, bool $subjectCaller): ?string
    {
        if (str_ends_with($path, '.py')) {
            return 'Repository-owned Python workflow file';
        }
        if (preg_match('/\bpython(?:[23](?:\.\d+)?)?\b[^\r\n]{0,80}?[\s\x22\x27]-[cm](?:[\s\x22\x27]|$)/i', $source)) {
            return 'Inline Python or Python module harness';
        }
        if ($subjectCaller) {
            return null;
        }
        if (str_ends_with($path, '.php')) {
            $source = token_get_all($source)
                |> (static fn(array $tokens): array => array_filter(
                    $tokens,
                    static fn(mixed $token): bool => is_array($token)
                        && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true),
                ))
                |> (static fn(array $tokens): array => array_column($tokens, 1))
                |> (static fn(array $strings): string => implode("\n", $strings));
        }
        return preg_match('/\bpython(?:[23](?:\.\d+)?)?\b/i', $source)
            ? 'Unclassified Python workflow invocation or declaration'
            : null;
    }
}
