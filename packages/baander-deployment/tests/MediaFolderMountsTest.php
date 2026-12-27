<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Infrastructure\Worker\DeploymentContainerRecipe;
use Baander\Configuration\ApplicationLayout;
use Baander\Core\MediaFolders;
use Baander\Deployment\Workers\Lifecycle;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** The rule for media folders against what mounts them: a folder it admits must never fail after the running server was stopped. */
final class MediaFolderMountsTest extends TestCase
{
    private const string RETIREMENT_OPTIONS = ':ro,noexec,nosuid,nodev,size=1m,mode=0555';

    /** Names the refused places are made of, names next to them, and names that need care in an argument. */
    private const array NAMES = [
        'home', 'anna', 'Music', '.ssh', '.local', 'var', 'mnt', 'run', 'media', 'www', 'html', 'docker.sock', 'root', 'boot', 'etc', 'dev', 'proc', 'sys', 'usr', 'bin', 'sbin', 'tmp',
        'lib', 'lib32', 'lib64', 'library', 'operator', 'operators', 'srv', 'baander', 'nas', '', '.', '..', '...', 'Müsik & Film', '日本', ' leading', 'trailing ', "Rock 'n' Roll", '$HOME #1 = 100%',
        'a,dst=', 'c:rw', 'e"f', 'g\\h', "i\nj", "k\u{85}l", "m\xffn", "o\u{a0}",
    ];

    public function testEveryAdmittedFolderIsMountedInWorkersAndOperatorAndCanBeRetired(): void
    {
        $random = new Randomizer(new Mt19937(20261227));
        $judged = ['admitted' => 0, 'refused' => 0];
        foreach ([ApplicationLayout::load()->root, '/srv/baander', '/opt/anna/app'] as $applicationRoot) {
            foreach ($this->folders($random) as $folder) {
                if (MediaFolders::problem($folder, $applicationRoot) !== null) {
                    ++$judged['refused'];
                    continue;
                }
                ++$judged['admitted'];
                $mounts = [
                    ['source' => $folder, 'target' => MediaFolders::DIRECTORY . '/music', 'role' => 'source', 'readOnly' => true],
                ];
                $shown = json_encode($folder, JSON_THROW_ON_ERROR);
                $retirement = Lifecycle::retirementMountArguments(['mediaMounts' => $mounts], $applicationRoot);
                self::assertSame(['--tmpfs', $folder . self::RETIREMENT_OPTIONS], $retirement, $shown);
                self::assertSame($folder, strstr($retirement[1], ':', true), 'Docker ends the path at the first colon.');
                [, $mount] = Lifecycle::sourceMountArguments(['sourceMountPolicy' => 'production', 'mediaMounts' => $mounts]);
                // Docker reads the argument as one CSV record and refuses a quotation mark inside a field.
                self::assertStringNotContainsString('"', $mount);
                self::assertSame(['type=bind', 'src=' . $folder, 'dst=' . $folder, 'readonly', 'bind-propagation=rprivate', 'bind-recursive=readonly'], str_getcsv($mount, escape: ''), $shown);
                self::assertSame($folder, trim($folder, " \u{a0}"), $shown);
                self::assertSame($mounts, array_map(static fn(array $admitted): array => [
                    'source' => $admitted['source'] ?? null, 'target' => $admitted['target'], 'role' => $admitted['role'], 'readOnly' => $admitted['readOnly'],
                ], $this->recipe($mounts, $applicationRoot)->mediaMounts), $shown);
            }
        }
        self::assertGreaterThan(1000, min($judged), 'The sample must hold folders of both kinds.');
    }

    public function testFoldersThatAreAdmittedTogetherAreAllRetired(): void
    {
        $applicationRoot = ApplicationLayout::load()->root;
        $together = 0;
        foreach (array_chunk($this->folders(new Randomizer(new Mt19937(1722))), 20) as $folders) {
            $admitted = array_diff_key($folders, MediaFolders::problems($folders, $applicationRoot));
            $together = max($together, count($admitted));

            $retired = array_filter(
                Lifecycle::retirementMountArguments(['mediaMounts' => MediaFolders::mounts($admitted)], $applicationRoot),
                static fn(string $argument): bool => $argument !== '--tmpfs',
            );
            $expected = array_map(static fn(string $folder): string => $folder . self::RETIREMENT_OPTIONS, $admitted);
            sort($expected);
            sort($retired);
            self::assertSame($expected, $retired);
        }
        self::assertGreaterThan(5, $together, 'Some samples must hold several folders that are admitted.');
    }

    /** @return list<string> */
    private function folders(Randomizer $random): array
    {
        $folders = array_map(static fn(string $name): string => '/' . $name, self::NAMES);
        for ($sample = 0; $sample < 6000; ++$sample) {
            $names = [];
            for ($depth = $random->getInt(1, 5); $depth > 0; --$depth) {
                $names[] = self::NAMES[$random->getInt(0, count(self::NAMES) - 1)];
            }
            $folders[] = '/' . implode('/', $names);
        }

        return $folders;
    }

    /** @param list<array<string,mixed>> $mounts */
    private function recipe(array $mounts, string $applicationRoot): DeploymentContainerRecipe
    {
        return new DeploymentContainerRecipe(
            'worker.baander.app',
            str_repeat('a', 32),
            'daemon',
            'sha256:' . str_repeat('b', 64),
            ['/usr/local/bin/php'],
            'private',
            DeploymentUnit::Control,
            'worker-ipc',
            $applicationRoot,
            new DeploymentProfile(),
            mediaMounts: $mounts,
        );
    }
}
