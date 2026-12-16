<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every Make target is a command, never a file: a file or directory of the same name, such as
 * docs/ or build/, would otherwise make Make call the target up to date and skip it.
 */
final class MakefilePhonyTargetsTest extends TestCase
{
    public function testEveryRuleTargetIsPhony(): void
    {
        $makefile = (string) file_get_contents(dirname(__DIR__, 3) . '/Makefile');

        self::assertSame([], self::targetsOutsidePhony($makefile), 'Add these targets to .PHONY.');
    }

    /** @param list<string> $missing */
    #[DataProvider('makefileProvider')]
    public function testTheCheckFindsATargetOutsidePhony(string $makefile, array $missing): void
    {
        self::assertSame($missing, self::targetsOutsidePhony($makefile));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function makefileProvider(): iterable
    {
        yield 'all phony' => [".PHONY: docs build\ndocs: ## Docs\n\t@true\nbuild: docs\n", []];
        yield 'single target missing' => [".PHONY: build\ndocs: ## Docs\n\t@true\nbuild: docs\n", ['docs']];
        yield 'multi-target rule' => [".PHONY: start\nbuild build-dev start: preview-up\n", ['build', 'build-dev']];
        yield 'phony across lines' => [".PHONY: a\n.PHONY: b\na:\nb:\n", []];
        yield 'variables are not rules' => ["TEST := php\nPHPSTAN = php: analyse\nX ?= 1\n.PHONY: a\na:\n", []];
        yield 'recipe lines are not rules' => [".PHONY: a\na:\n\t@echo 'b: c'\n", []];
    }

    /** @return list<string> */
    private static function targetsOutsidePhony(string $makefile): array
    {
        $targets = [];
        $phony = [];
        foreach (explode("\n", $makefile) as $line) {
            if (preg_match('~^\.PHONY\s*:(.*)$~', $line, $match) === 1) {
                $phony = [...$phony, ...self::words($match[1])];
            } elseif (preg_match('~^([A-Za-z0-9_][A-Za-z0-9_. -]*?)\s*:(?![:=])~', $line, $match) === 1) {
                $targets = [...$targets, ...self::words($match[1])];
            }
        }

        return array_diff(array_unique($targets), $phony) |> array_values(...);
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('~\s+~', trim($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
