<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Suites;

use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Inventory\Collector;
use FilesystemIterator;
use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SimpleXMLElement;

/**
 * Backs the backend group's one selection exclusion: no file the backend suites load or read
 * names a path under `ui/web/src`. A PHP string that names it, or that ends in `ui/web` and could
 * be joined with `src`, counts as a read; so does any line of another text file that names it.
 * Comments do not count.
 */
final class BackendWebSourceExclusionTest extends TestCase
{
    /** Folders the backend suites load besides those phpunit.xml.dist lists. */
    private const array FOLDERS = ['src', 'tests', 'config', 'templates', 'bin', 'migrations'];
    private const array TEXT = ['yaml', 'yml', 'twig', 'js', 'mjs', 'cjs', 'ts', 'json', 'sh', 'xml', 'neon', 'py', 'html'];
    /** Strings that name the folder without reading it, by file. */
    private const array ALLOWED = [
        // The frontend job's working directory and an assertion message, compared against ci.yaml.
        'tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php' => ['ui/web', 'The desktop renderer typecheck reads ../web/src and ../web/node_modules.'],
    ];

    private string $fixture = '';

    protected function tearDown(): void
    {
        if ($this->fixture !== '') {
            Collector::remove($this->fixture);
        }
    }

    public function testNoBackendFileReadsTheWebClientSources(): void
    {
        $root = dirname(__DIR__, 4);
        self::assertSame([], self::reads($root));
    }

    public function testAPlantedReadUnderTestsOrSourceIsFound(): void
    {
        $this->fixture = sys_get_temp_dir() . '/baander-web-source-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->fixture . '/tests/Unit');
        PrivateDirectory::prepare($this->fixture . '/src');
        PrivateDirectory::prepare($this->fixture . '/config');
        file_put_contents($this->fixture . '/phpunit.xml.dist', '<phpunit><source><include><directory>src</directory></include></source></phpunit>');
        file_put_contents($this->fixture . '/tests/Unit/ReadsTest.php', "<?php\n// ui/web/src in a comment is no read\n\$a = file_get_contents(__DIR__ . '/../../ui/web/src/main.tsx');\n");
        file_put_contents($this->fixture . '/src/Joins.php', "<?php\n\$root = dirname(__DIR__) . \"/ui/web\";\n\$b = \$root . '/' . 'src';\n");
        file_put_contents($this->fixture . '/config/assets.yaml', "paths:\n    - '%kernel.project_dir%/ui/web/src'\n");
        self::assertSame(
            ['config/assets.yaml:2', 'src/Joins.php:2', 'tests/Unit/ReadsTest.php:3'],
            array_map(static fn(string $read): string => strstr($read, ' ', true) ?: $read, self::reads($this->fixture)),
        );
    }

    /** @return list<string> each read as `path:line text`, sorted */
    private static function reads(string $root): array
    {
        $reads = [];
        foreach (self::files($root) as $path) {
            $relative = substr($path, strlen($root) + 1);
            $allowed = self::ALLOWED[$relative] ?? [];
            foreach (self::strings($path) as [$line, $text]) {
                if (!in_array($text, $allowed, true) && (str_contains($text, 'web/src') || preg_match('~(?:^|/)ui/web/?$~', $text) === 1)) {
                    $reads[] = $relative . ':' . $line . ' ' . $text;
                }
            }
        }
        sort($reads);
        return $reads;
    }

    /** @return list<string> */
    private static function files(string $root): array
    {
        $folders = self::FOLDERS;
        $configuration = @simplexml_load_file($root . '/phpunit.xml.dist');
        if ($configuration instanceof SimpleXMLElement) {
            foreach ($configuration->xpath('//directory') ?: [] as $directory) {
                $folders[] = rtrim(preg_replace('~^\./~', '', trim((string) $directory)) ?? '', '/');
            }
        }
        $files = [];
        foreach (array_unique($folders) as $folder) {
            if (!is_dir($root . '/' . $folder)) {
                continue;
            }
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS));
            foreach ($entries as $entry) {
                $path = (string) $entry;
                $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                if (preg_match('~/(?:vendor|node_modules)/~', $path) !== 1 && ($extension === 'php' || in_array($extension, self::TEXT, true))) {
                    $files[$path] = true;
                }
            }
        }
        return array_keys($files);
    }

    /** @return iterable<array{int,string}> each string literal of a PHP file, or each line of another text file */
    private static function strings(string $path): iterable
    {
        $source = (string) file_get_contents($path);
        if (!str_ends_with($path, '.php')) {
            foreach (explode("\n", $source) as $index => $line) {
                yield [$index + 1, trim($line)];
            }
            return;
        }
        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                yield [$token->line, substr($token->text, 1, -1)];
            } elseif ($token->is([T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML])) {
                yield [$token->line, $token->text];
            }
        }
    }
}
