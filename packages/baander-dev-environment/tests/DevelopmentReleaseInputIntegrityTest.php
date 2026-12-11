<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\Configuration\ToolingConfiguration;
use Baander\DevEnvironment\State\ReleaseContract;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\WorkflowError;
use Baander\Containers\Docker\Target;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DevelopmentReleaseInputIntegrityTest extends TestCase
{
    private string $root;
    private InstanceStateStore $store;
    /** @var array<string,mixed> */
    private array $instance;
    /** @var array<string,mixed> */
    private array $release;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-release-integrity-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->root . '/source/src');
        PrivateDirectory::prepare($this->root . '/source/migrations');
        PrivateDirectory::prepare($this->root . '/source/bin');
        AtomicFile::write($this->root . '/source/Dockerfile', "FROM php:8.5\nWORKDIR /srv/baander\n");
        AtomicFile::write($this->root . '/source/bin/console', '<?php // console');
        AtomicFile::write($this->root . '/source/src/Entry.php', '<?php // original application');
        AtomicFile::write($this->root . '/source/migrations/Version20261029000000.php', '<?php // original migration');
        symlink('../bin/console', $this->root . '/source/src/console-link');
        $this->store = new InstanceStateStore($this->root . '/state');
        $this->instance = [
            'id' => 'preview-0123456789abcdef', 'project' => 'release-integrity',
            'docker' => new Target('/bin/true', 'unix:///tmp/baander.app-integrity.sock', 'saved-daemon', null, null)->toArray(),
            'media' => [['source' => $this->root . '/missing-media', 'target' => '/media/movies']],
            'libraries' => [['slug' => 'movies', 'name' => 'Movies', 'type' => 'movies', 'source' => $this->root . '/missing-media', 'target' => '/media/movies']],
            'state_mounts' => ['storage' => ['type' => 'volume', 'source' => 'retained-storage', 'target' => '/srv/baander/storage']],
            'volumes' => ['database' => 'retained-database', 'storage' => 'retained-storage'],
            'postgres_image' => 'sha256:retained-postgres', 'redis_image' => 'sha256:retained-redis',
        ];
        AtomicFile::write($this->store->directory($this->instance['id']) . '/env.json', "{\"APP_SECRET\":\"retained-private-fixture\"}\n");
        $this->release = ['revision' => 'materialized-revision', 'source' => $this->root . '/source',
            'layout' => ['version' => 1, 'root' => '/srv/baander']];
        foreach (ReleaseContract::IMAGE_KEYS as $key) {
            $this->release[$key] = 'sha256:' . hash('sha256', $key);
        }
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    private function prepared(): ReleaseContract
    {
        return ReleaseContract::prepared($this->release, $this->instance, ToolingConfiguration::resolve(), $this->store);
    }

    public function testUnchangedMaterializedSourceAndPrivateEnvironmentCanResume(): void
    {
        $contract = $this->prepared();
        $environment = $this->store->directory($this->instance['id']) . '/env.json';
        $data = $contract->toArray();
        self::assertSame($environment, $data['environmentFile']);
        self::assertSame(hash_file('sha256', $environment), $data['inputs'][$environment]);
        self::assertEquals(['type' => 'file', 'digest' => hash('xxh128', '<?php // original migration'), 'mode' => 0600], $data['sourceIdentity']['migrations/Version20261029000000.php']);
        self::assertEquals(['type' => 'link', 'digest' => hash('xxh128', '../bin/console'), 'mode' => 0777], $data['sourceIdentity']['src/console-link']);
        $identityJson = json_encode($data['sourceIdentity'], JSON_THROW_ON_ERROR);
        self::assertSame(hash('xxh128', $identityJson), $data['sourceDigest']);
        $contract->validateInputs($this->instance);
        self::assertDirectoryDoesNotExist($this->root . '/missing-media');
    }

    public function testMovedRuntimeAndControllerResourcesAreCapturedAsPrivateInputs(): void
    {
        $resources = [
            'baander-configuration/resources/application-layout.json',
            'baander-process/resources/process-group.sh',
            'baander-dev-environment/resources/controller-launcher.php',
            'baander-dev-qualification/resources/qualification/sentinel.php',
            'baander-dev-dependencies/resources/php-dependencies.json',
        ];
        foreach ($resources as $resource) {
            AtomicFile::write($this->root . '/source/packages/' . $resource, 'retained resource');
        }
        $inputs = $this->prepared()->toArray()['inputs'];
        foreach ($resources as $resource) {
            self::assertSame(hash('sha256', 'retained resource'), $inputs[$this->root . '/source/packages/' . $resource]);
        }
    }

    public function testSavedContractSurvivesAtomicJsonCanonicalization(): void
    {
        $path = $this->root . '/saved-release.json';
        AtomicFile::writeJson($path, $this->prepared()->toArray());
        $saved = AtomicFile::readJson($path);
        $digestLengths = static fn(array $digests): array => array_map(strlen(...), $digests) |> array_unique(...) |> array_values(...);
        $identityDigests = array_column($saved['sourceIdentity'], 'digest');
        self::assertSame([32], $digestLengths($identityDigests));
        self::assertSame(32, strlen($saved['sourceDigest']));
        self::assertSame([64], $digestLengths($saved['inputs']));
        $contract = ReleaseContract::fromArray($saved);
        $contract->validateInputs($this->instance);
        self::assertSame('materialized-revision', $contract->toArray()['revision']);
    }

    /** @return iterable<string,array{string}> */
    public static function sourceChanges(): iterable
    {
        yield 'application edit' => ['application'];
        yield 'migration edit' => ['migration'];
        yield 'source file removed' => ['removed'];
        yield 'source file added' => ['added'];
        yield 'source permissions changed' => ['mode'];
        yield 'source link changed' => ['link'];
    }

    #[DataProvider('sourceChanges')]
    public function testMaterializedSourceChangesBlockActivation(string $change): void
    {
        $contract = $this->prepared();
        if ($change === 'application') {
            file_put_contents($this->root . '/source/src/Entry.php', '<?php // changed application');
        } elseif ($change === 'migration') {
            file_put_contents($this->root . '/source/migrations/Version20261029000000.php', '<?php // changed migration');
        } elseif ($change === 'removed') {
            unlink($this->root . '/source/src/Entry.php');
        } elseif ($change === 'mode') {
            chmod($this->root . '/source/src/Entry.php', 0640);
        } elseif ($change === 'link') {
            unlink($this->root . '/source/src/console-link');
            symlink('Entry.php', $this->root . '/source/src/console-link');
        } else {
            file_put_contents($this->root . '/source/src/Added.php', '<?php // added after preparation');
        }
        $this->expectException(WorkflowError::class);
        $contract->validateInputs($this->instance);
    }

    public function testChangedGeneratedArtifactBlocksMatchingPreparedActivation(): void
    {
        $contract = $this->prepared();
        $compose = $this->root . '/compose.json';
        AtomicFile::write($compose, '{"services":{}}');
        $instance = $this->instance + ['generated_inputs' => ['release' => $contract->toArray()['sourceDigest'],
            'files' => [$compose => hash_file('sha256', $compose)]]];
        AtomicFile::write($compose, '{"services":{"unexpected":{}}}');
        $this->expectExceptionMessage('Saved Compose or frontend configuration changed');
        $contract->validateInputs($instance);
    }

    public function testGeneratedOwnershipCanBeValidatedWithMissingSourceAndMedia(): void
    {
        $contract = $this->prepared();
        $compose = $this->root . '/compose.json';
        AtomicFile::write($compose, '{"services":{}}');
        $instance = $this->instance + ['generated_inputs' => ['release' => $contract->toArray()['sourceDigest'],
            'files' => [$compose => hash_file('sha256', $compose)]]];
        rename($this->root . '/source', $this->root . '/source-unavailable');
        ReleaseContract::validateGeneratedInputs($instance);
        self::assertDirectoryDoesNotExist($this->root . '/source');
        self::assertDirectoryDoesNotExist($this->root . '/missing-media');
    }

    public function testPrivateEnvironmentChangeBlocksActivation(): void
    {
        $contract = $this->prepared();
        AtomicFile::write($this->store->directory($this->instance['id']) . '/env.json', "{\"APP_SECRET\":\"changed-identity\"}\n");
        $this->expectException(WorkflowError::class);
        $contract->validateInputs($this->instance);
    }

    public function testPreparedEffectiveConfigurationCapturesRetainedMountsAndServicePins(): void
    {
        $effective = $this->prepared()->toArray()['effective'];
        foreach (['state_mounts', 'volumes', 'postgres_image', 'redis_image'] as $key) {
            self::assertSame($this->instance[$key], $effective[$key] ?? null);
        }
    }

    /** @return iterable<string,array{string}> */
    public static function incompleteInventories(): iterable
    {
        yield 'source entry omitted' => ['source'];
        yield 'all source entries omitted' => ['empty-source'];
        yield 'private environment omitted' => ['environment'];
    }

    #[DataProvider('incompleteInventories')]
    public function testIncompleteInventoryCannotBecomeAValidSavedContract(string $missing): void
    {
        $data = $this->prepared()->toArray();
        if ($missing === 'source') {
            unset($data['sourceIdentity']['src/Entry.php']);
        } elseif ($missing === 'empty-source') {
            $data['sourceIdentity'] = [];
            $data['sourceDigest'] = hash('xxh128', json_encode([], JSON_THROW_ON_ERROR));
        } else {
            unset($data['inputs'][$data['environmentFile']]);
        }
        $this->expectException(WorkflowError::class);
        ReleaseContract::fromArray($data);
    }

    public function testASourceIdentityDigestOfAnotherLengthIsRefused(): void
    {
        $data = $this->prepared()->toArray();
        $data['sourceIdentity']['src/Entry.php']['digest'] = str_repeat('0', 64);
        $data['sourceDigest'] = hash('xxh128', json_encode($data['sourceIdentity'], JSON_THROW_ON_ERROR));
        $this->expectExceptionMessage('Invalid materialized source inventory.');
        ReleaseContract::fromArray($data);
    }

    public function testEmptyInputInventoryCannotBecomeAValidSavedContract(): void
    {
        $data = $this->prepared()->toArray();
        $data['inputs'] = [];
        $this->expectException(WorkflowError::class);
        ReleaseContract::fromArray($data);
    }
}
