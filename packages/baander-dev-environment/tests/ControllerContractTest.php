<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\DevEnvironment\Release\ReleaseHandover;
use Baander\Filesystem\AtomicFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The controller code of one revision reads what that of another one saved, so a field that both
 * sides of the same commit rename still breaks. The contract lists the names; whoever changes the
 * list reads there when its version has to go up.
 */
final class ControllerContractTest extends TestCase
{
    /** @return iterable<string,array{string,string,string}> the list, the names that are read, and the files that read them */
    public static function names(): iterable
    {
        yield 'the saved instance' => ['instance', '/\$(?:instance|current|observed)\[\'([a-z_]+)\'\]/', '{*.php,*/*.php}'];
        yield 'its releases' => ['release', '/(?:\$(?:release|previous|retained)|\[\'(?:release|prepared_release)\'\](?: \?\? null\))?)\[\'([a-zA-Z]+)\'\]/', 'Release/{Updater,ReleaseHandover}.php'];
        yield 'the handover' => ['handover', '/\$(?:handover|report)\[\'([a-z_]+)\'\]/', 'Release/{Updater,ReleaseHandover}.php'];
    }

    #[DataProvider('names')]
    public function testTheContractNamesEveryFieldThatIsReadAndEachOneIsWritten(string $list, string $reads, string $files): void
    {
        $contract = self::contract()[$list];
        preg_match_all($reads, self::code($files), $read);
        // Keys of Docker's own documents start with a capital letter.
        $read = array_filter(array_unique($read[1]), static fn(string $name): bool => !ctype_upper($name[0])) |> array_values(...);
        self::assertEqualsCanonicalizing($contract, $read, 'Read "about" in controller-contract.json before you change its list "' . $list . '".');
        preg_match_all('/\'([a-zA-Z_]+)\' =>|\[\'([a-zA-Z_]+)\'\](?:\[\$\w+\])? = /', self::code('{*.php,*/*.php}'), $written);
        self::assertEmpty(array_diff($contract, $written[1], $written[2]), 'Nothing writes some fields of the contract.');
    }

    public function testTheContractNamesThePhasesTheStepsAndTheCommand(): void
    {
        $contract = self::contract();
        $code = self::code('{Cli,Release/Updater,Runtime/Database}.php');
        preg_match_all('/\'phase\' => \'([a-z_]+)\'/', $code, $written);
        self::assertEmpty(array_diff($written[1], $contract['phases']), 'The contract misses a phase.');
        foreach ($contract['phases'] as $phase) {
            self::assertStringContainsString("'" . $phase . "'", $code);
        }
        self::assertSame([ReleaseHandover::START, ReleaseHandover::RESUME, ReleaseHandover::RESTORE, ReleaseHandover::REPAIR, ReleaseHandover::REBUILD], $contract['steps']);
        self::assertStringContainsString(' ' . ReleaseHandover::COMMAND . ' ', $contract['command']);
    }

    /** What the launcher of this contract does is in its copy below Fixtures, which another launcher does not replace. */
    public function testTheContractNamesWhatTheLauncherAndTheCopiesShare(): void
    {
        ['version' => $version, 'launcher' => $shared] = self::contract();
        $payload = (string) file_get_contents(dirname(__DIR__) . '/src/Controller/ControllerPayload.php');
        foreach ([dirname(__DIR__) . '/resources/controller-launcher.php', __DIR__ . '/Fixtures/controller-launcher-' . $version . '.php'] as $path) {
            $launcher = (string) file_get_contents($path);
            preg_match_all("~\\\$root \\. '/([a-z.]+/?)'~", $launcher, $files);
            // It writes the next selection beside the file first.
            $used = array_diff(array_unique($files[1]), ['.selected.json']) |> array_values(...);
            self::assertEqualsCanonicalizing($shared['files'], $used, 'Read "launcher" in controller-contract.json before you change what the launcher uses.');
            preg_match_all("~\\\$GLOBALS\\['(\\w+)'\\]~", $launcher, $globals);
            self::assertEqualsCanonicalizing($shared['globals'], array_unique($globals[1]));
            foreach ($shared['selection'] as $field) {
                self::assertStringContainsString("'" . $field . "' => ", $launcher);
                self::assertStringContainsString("'" . $field . "' => ", $payload);
            }
            self::assertStringContainsString("['root' => \$root, 'id' => \$id]", $launcher);
            self::assertStringContainsString("=== 'accepted'", $launcher);
            [$directory, $entry] = explode('/ID', $shared['entry']);
            self::assertStringContainsString("'/" . $directory . "/' . \$generation . '" . $entry . "'", $launcher);
        }
        foreach ($shared['files'] as $file) {
            self::assertStringContainsString("'/" . $file, $payload, 'The copies use another name.');
        }
        self::assertStringContainsString("? '" . implode("' : '", $shared['ends']) . "'", $payload);
        self::assertStringContainsString("\$GLOBALS['baanderControllerEnd']", $payload);
    }

    /** @return array<string,mixed> */
    private static function contract(): array
    {
        return AtomicFile::readJson(dirname(__DIR__) . '/resources/controller-contract.json');
    }

    private static function code(string $files): string
    {
        return implode("\n", array_map(file_get_contents(...), glob(dirname(__DIR__) . '/src/' . $files, GLOB_BRACE) ?: []));
    }
}
