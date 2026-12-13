<?php

declare(strict_types=1);

namespace Baander\DevCi\Backend;

use Baander\Configuration\ApplicationLayout;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use RuntimeException;

/**
 * The committed weights that balance the stack lanes: each stack-lane file's test time from a
 * run's JUnit reports, plus the fixed cost every file pays in a lane for its fresh worker.
 */
final class TestWeights
{
    public const string MANIFEST = 'scripts/backend-test-weights.json';

    /** @return array<string,float|int> seconds by test file relative to the application root */
    public static function read(string $root): array
    {
        $weights = json_decode((string) file_get_contents($root . '/' . self::MANIFEST), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($weights)) {
            throw new RuntimeException('Invalid backend test weights: ' . self::MANIFEST);
        }
        return $weights;
    }

    /**
     * @param string $artifacts a backend run's artifact directory
     * @return array<string,float> seconds by test file relative to the application root, in path order
     */
    public static function fromRun(string $artifacts, float $perFileSeconds, string $applicationRoot): array
    {
        $seconds = [];
        foreach (glob($artifacts . '/run/*.junit.xml') ?: [] as $report) {
            $manifest = json_decode((string) file_get_contents(substr($report, 0, -strlen('.junit.xml')) . '.json'), true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($manifest) || ($manifest['services'] ?? null) !== true) {
                continue;
            }
            $document = new DOMDocument();
            if (!$document->load($report, LIBXML_NONET)) {
                throw new RuntimeException('Invalid JUnit report: ' . $report);
            }
            foreach ($document->getElementsByTagName('testcase') as $case) {
                $file = self::relative($case, $applicationRoot);
                $seconds[$file] = ($seconds[$file] ?? 0.0) + (float) $case->getAttribute('time');
            }
        }
        ksort($seconds, SORT_STRING);
        return array_map(static fn(float $time): float => round($time + $perFileSeconds, 1), $seconds);
    }

    /**
     * The test file of a test case: its class suite's file. A case's own file attribute names the
     * file that declares the method, which for an inherited or trait method is not the test file.
     */
    private static function relative(DOMElement $case, string $applicationRoot): string
    {
        $suite = $case->parentNode;
        while ($suite instanceof DOMElement && !$suite->hasAttribute('file')) {
            $suite = $suite->parentNode;
        }
        $file = ($suite instanceof DOMElement ? $suite : $case)->getAttribute('file');
        return str_starts_with($file, $applicationRoot . '/') ? substr($file, strlen($applicationRoot) + 1) : $file;
    }

    /** @param list<string> $arguments */
    public static function main(array $arguments, string $root): int
    {
        $perFile = null;
        $artifacts = [];
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--per-file-seconds=')) {
                $seconds = substr($argument, strlen('--per-file-seconds='));
                $perFile = filter_var($seconds, FILTER_VALIDATE_FLOAT);
            } else {
                $artifacts[] = $argument;
            }
        }
        if (!is_float($perFile) || $perFile < 0 || count($artifacts) !== 1) {
            throw new InvalidArgumentException('Usage: generate-backend-test-weights.php --per-file-seconds=SECONDS RUN_ARTIFACTS');
        }
        $layout = ApplicationLayout::load($root . '/packages/baander-configuration/resources/application-layout.json');
        $weights = self::fromRun($artifacts[0], $perFile, $layout->root);
        fwrite(STDOUT, json_encode($weights, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n");
        return 0;
    }
}
