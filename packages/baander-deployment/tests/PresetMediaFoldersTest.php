<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\HardwareEncoder;
use Baander\Configuration\ApplicationLayout;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\Core\MediaFolders;
use Baander\Deployment\Preset;
use Baander\Deployment\Presets\Configuration;
use Baander\Deployment\Presets\MediaFolderFindings;
use Baander\Deployment\Presets\MediaFoldersRefused;
use Baander\Deployment\Presets\Renderer;
use Baander\Deployment\Presets\StateStore;
use Baander\Deployment\Profiles\ImageProfile;
use Baander\Deployment\Workers\Configuration as WorkerConfiguration;
use Baander\Deployment\Workers\Lifecycle;
use Baander\Filesystem\AtomicFile;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Tests\Tooling\Support\WorkerCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PresetMediaFoldersTest extends TestCase
{
    private const array FOLDERS = ['music' => '/srv/Müsik & Film $HOME', '2024' => '/mnt/nas/films'];

    private string $directory;
    private StateStore $store;

    /** @var list<list<string>> the arguments of each Docker command, without the endpoint's */
    private array $commands = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander.app-preset-' . bin2hex(random_bytes(8));
        $this->store = new StateStore($this->directory);
        AtomicFile::write($this->directory . '/compose-fixture.json', '{}');
    }

    protected function tearDown(): void
    {
        Collector::remove($this->directory);
    }

    /** @param array<array-key,string> $folders */
    private static function configuration(array $folders = self::FOLDERS): Configuration
    {
        return Configuration::fromArray([...PresetDeploymentTest::configuration(), ...($folders === [] ? [] : ['mediaFolders' => $folders])]);
    }

    private static function profile(): ImageProfile
    {
        return ImageProfile::fromArray([
            'version' => 2,
            'deployment' => json_decode(new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)->toJson(), true, flags: JSON_THROW_ON_ERROR),
            'autoscaling' => ['minimumConcurrency' => 1, 'maximumConcurrency' => 1],
            'runtime' => ['phpHeapMiB' => 256, 'scheduledConsoleMiB' => 320],
        ]);
    }

    /**
     * A preset over a daemon that answers as a running one does, but for the given answers. An
     * answer takes a command's arguments and returns null to leave the command alone.
     *
     * @param \Closure(list<string>): (ProcessResult|string|null)|null $answer
     * @param array<string,string> $environment
     */
    private function preset(?\Closure $answer = null, array $environment = []): Preset
    {
        $executor = $this->createStub(CommandExecutor::class);
        $executor->method('run')->willReturnCallback(function (ProcessSpec $command, CompletionPolicy $policy) use ($answer): ProcessResult {
            $arguments = array_slice($command->argv, 3);
            $this->commands[] = $arguments;
            $result = ($answer === null ? null : $answer($arguments)) ?? match ($arguments[0]) {
                'info' => '{"ID":"owned-daemon","DockerRootDir":"/mnt/fast/docker"}',
                'image' => in_array('--format', $arguments, true) ? 'sha256:' . str_repeat('a', 64) : json_encode([self::image()], JSON_THROW_ON_ERROR),
                'network' => self::answer(1),
                'inspect' => '[]',
                default => '',
            };

            return $policy->complete(is_string($result) ? self::answer(0, $result) : $result, $command);
        });
        $target = new Target('/usr/bin/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);

        return new Preset($this->store, new Client($executor, $target, []), $executor, $environment);
    }

    private static function answer(int $status, string $stdout = '', string $stderr = '', bool $timedOut = false): ProcessResult
    {
        return new ProcessResult($status, null, $timedOut, false, $stdout, $stderr, 0);
    }

    /** @return array<string,mixed> */
    private static function image(): array
    {
        $layout = ApplicationLayout::load();

        return ['Config' => ['Env' => ['APP_HOME=' . $layout->root], 'WorkingDir' => $layout->root, 'Labels' => [
            ApplicationLayout::IMAGE_LABEL => json_encode($layout->toArray(), JSON_THROW_ON_ERROR),
            'org.opencontainers.image.revision' => 'current',
        ]]];
    }

    /**
     * @param array<array-key,string> $folders the media folders of the deployment that runs
     * @param array<array-key,string> $leftOut those it runs without, with their reasons
     */
    private function saveRunning(array $folders, array $leftOut = []): void
    {
        $this->store->save(['version' => 1, 'phase' => 'running', 'owner' => 'owned', 'configuration' => self::configuration($folders)->toArray(),
            'layout' => ApplicationLayout::load()->toArray(), 'images' => ['application' => ['id' => 'sha256:' . str_repeat('a', 64)]], 'target' => new Target('/usr/bin/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null)->toArray(),
            'profile' => self::profile()->toArray(), 'profileFingerprint' => self::profile()->fingerprint(),
            'composeFile' => $this->directory . '/compose-fixture.json', 'composeHash' => hash('sha256', '{}'), 'configurationVolumes' => []] + ($leftOut === [] ? [] : ['mediaFoldersLeftOut' => $leftOut]));
    }

    /** @param array<array-key,string> $folders */
    private function refusal(Preset $preset, array $folders = self::FOLDERS): MediaFoldersRefused
    {
        try {
            $preset->start(self::configuration($folders));
        } catch (MediaFoldersRefused $refusal) {
            return $refusal;
        }
        self::fail('The start went on with a media folder it could not read.');
    }

    /** @return \Closure(list<string>): ?ProcessResult answers a look at the folder with this path */
    private static function look(string $folder, ProcessResult $answer): \Closure
    {
        return static fn(array $arguments): ?ProcessResult => $arguments[0] === 'run' && str_ends_with($arguments[array_key_last($arguments)], '=' . $folder) ? $answer : null;
    }

    /** @return list<string> the commands that change something, by their verb */
    private function changes(): array
    {
        return array_map(
            static fn(array $command): string => $command[0] === 'compose' ? 'compose ' . ($command[5] ?? $command[1]) : $command[0],
            $this->commands,
        )
            |> (static fn(array $verbs): array => array_diff($verbs, ['info', 'image', 'network', 'inspect', 'run', 'compose exec', 'compose ps', 'compose version']))
            |> array_values(...);
    }

    public function testFoldersReachWebAndWorkersReadOnlyBesideTheMediaVolume(): void
    {
        $configuration = self::configuration();
        $layout = ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']);
        self::assertSame([
            ['volume' => 'baander-preset-media', 'target' => '/storage/media', 'role' => 'source', 'readOnly' => true],
            ['source' => '/srv/Müsik & Film $HOME', 'target' => '/media/music', 'role' => 'source', 'readOnly' => true],
            ['source' => '/mnt/nas/films', 'target' => '/media/2024', 'role' => 'source', 'readOnly' => true],
        ], array_filter(Renderer::mediaMounts($configuration, $layout), static fn(array $mount): bool => $mount['role'] === 'source') |> array_values(...));

        $images = array_fill_keys(Configuration::IMAGE_ROLES, ['id' => 'sha256:' . str_repeat('a', 64)]);
        $web = Renderer::render($configuration, $images, $layout, self::profile(), '', 'owner')['services']['web'];
        $bind = ['propagation' => 'rprivate', 'create_host_path' => false, 'recursive' => 'readonly'];
        self::assertSame([
            ['type' => 'bind', 'source' => '/srv/Müsik & Film $$HOME', 'target' => '/media/music', 'read_only' => true, 'bind' => $bind],
            ['type' => 'bind', 'source' => '/mnt/nas/films', 'target' => '/media/2024', 'read_only' => true, 'bind' => $bind],
        ], array_filter($web['volumes'], static fn(array $mount): bool => $mount['type'] === 'bind') |> array_values(...));
        self::assertContains(['type' => 'volume', 'source' => 'media', 'target' => '/storage/media', 'read_only' => true], $web['volumes']);
        self::assertSame('/storage/media', $web['environment']['MEDIA_STORAGE_PATH']);
    }

    public function testAConfigurationKeepsItsFoldersAndOneWithoutThemSaysNothingOfThem(): void
    {
        $configuration = self::configuration();
        self::assertSame(self::FOLDERS, $configuration->mediaFolders);
        $saved = json_decode(json_encode($configuration->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertEquals($configuration, Configuration::fromArray($saved));
        // A library may be called 0, which JSON then writes as a list.
        $list = json_decode(json_encode(self::configuration(['0' => '/srv/music'])->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([0 => '/srv/music'], Configuration::fromArray($list)->mediaFolders);

        self::assertArrayNotHasKey('mediaFolders', self::configuration([])->toArray());
        self::assertEquals(self::configuration([]), Configuration::fromArray([...PresetDeploymentTest::configuration(), 'mediaFolders' => []]));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function malformedFolders(): iterable
    {
        yield 'a path alone' => ['/srv/music', 'mediaFolders must name folders, for example {"music": "/srv/music"}.'];
        yield 'no slug' => [['My Music' => '/srv/music'], 'The name "My Music" cannot be used for a media folder. Use lowercase letters and digits, with single hyphens between them, for example my-music.'];
        yield 'options' => [['music' => ['path' => '/srv/music']], 'mediaFolders needs a path for music, for example "/srv/music".'];
        yield 'an empty path' => [['music' => ''], 'mediaFolders needs a path for music, for example "/srv/music".'];
    }

    #[DataProvider('malformedFolders')]
    public function testMalformedFoldersAreRefused(mixed $folders, string $message): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException($message));
        Configuration::fromArray([...PresetDeploymentTest::configuration(), 'mediaFolders' => $folders]);
    }

    /** Stopping reads the saved configuration, so the list of refused places may not touch it. */
    public function testASavedConfigurationWithAFolderRefusedTodayIsStillStopped(): void
    {
        $this->saveRunning(['music' => '/home/anna']);
        self::assertSame('stopped', $this->preset()->stop()['phase']);
        self::assertSame(['compose down'], $this->changes());
    }

    public function testANewFolderThatCannotBeReadRefusesTheStartBeforeTheStop(): void
    {
        $this->saveRunning(['music' => self::FOLDERS['music']]);
        $saved = $this->store->load();
        $refusal = $this->refusal($this->preset(self::look('/mnt/nas/films', self::answer(3, "/mnt/nas/films is empty.\n"))));

        self::assertSame(['2024' => '/mnt/nas/films is empty.'], $refusal->problems);
        self::assertSame("Bånder did not start, because of its media folders:\n- /mnt/nas/films is empty.\n  If you no longer want this folder, remove \"2024\" from mediaFolders in the configuration.", $refusal->getMessage());
        self::assertSame([], $this->changes());
        self::assertSame($saved, $this->store->load());

        $looks = array_filter($this->commands, static fn(array $command): bool => $command[0] === 'run') |> array_values(...);
        self::assertCount(2, $looks);
        $image = (int) array_search('sha256:' . str_repeat('a', 64), $looks[0], true);
        self::assertSame(['-n', ApplicationLayout::load()->root . '/bin/check-media-folders.php', 'mounted', '--saved', 'music=/srv/Müsik & Film $HOME'], array_slice($looks[0], $image + 1));
        self::assertSame(['mounted', '2024=/mnt/nas/films'], array_slice($looks[1], -2), 'A new folder must hold only media.');
        $options = array_slice($looks[0], 0, $image);
        self::assertContains('type=bind,src=/srv/Müsik & Film $HOME,dst=/media/music,readonly,bind-propagation=rprivate,bind-recursive=readonly', $options);
        foreach ([['--network', 'none'], ['--cap-drop', 'ALL'], ['--security-opt', 'no-new-privileges'], ['--pull', 'never'], ['--entrypoint', 'php']] as [$option, $value]) {
            self::assertSame($value, $options[array_search($option, $options, true) + 1], $option);
        }
        self::assertContains('--read-only', $options);
        self::assertContains('--no-healthcheck', $options);
        // The image's own user and Docker's own SELinux label decide what the server may read.
        self::assertNotContains('--user', $options);
        self::assertNotContains('label=disable', $options);
    }

    /** @return iterable<string, array{array<array-key,string>, array<string,string>, string}> */
    public static function foldersRefusedByTheirPath(): iterable
    {
        yield 'a whole home' => [['music' => '/home/martin'], [], '/home/martin is a whole home'];
        yield 'a path that Docker misreads' => [['music' => '/srv/a,dst=/usr'], [], 'contains a comma'];
        yield 'over Docker\'s data' => [['music' => '/mnt/fast'], [], 'because Docker keeps its files in /mnt/fast/docker'];
        yield 'over the application in the image' => [['music' => '/var/www'], [], 'belongs to the operating system'];
        yield 'two that overlap' => [['music' => '/srv/music', 'live' => '/srv/music/live'], [], '/srv/music/live and /srv/music overlap'];
        yield 'the installation directory' => [['music' => '/home/anna/baander/music'], ['BAANDER_INSTALL_DIR' => '/home/anna/baander'], 'because this installation of Bånder keeps its files in /home/anna/baander'];
    }

    /**
     * @param array<array-key,string> $folders
     * @param array<string,string> $environment
     */
    #[DataProvider('foldersRefusedByTheirPath')]
    public function testAPathIsRefusedBeforeDockerMountsIt(array $folders, array $environment, string $reason): void
    {
        $this->saveRunning([]);
        $refusal = $this->refusal($this->preset(environment: $environment), $folders);

        self::assertStringContainsString($reason, $refusal->getMessage());
        self::assertSame([], $this->changes());
        $mounted = array_filter($this->commands, static fn(array $command): bool => $command[0] === 'run' && str_ends_with($command[array_key_last($command)], $folders[array_key_last($refusal->problems)]));
        self::assertSame([], $mounted);
        self::assertSame('running', $this->store->load()['phase']);
    }

    public function testTheStateDirectoryIsNoMediaFolder(): void
    {
        // A controller container keeps its state in a volume, which the host has somewhere else.
        $preset = $this->preset(static fn(array $arguments): ?string => $arguments === ['volume', 'inspect', 'state'] ? '[{"Mountpoint":"/srv/volumes/state/_data"}]' : null, ['BAANDER_STATE_VOLUME' => 'state']);
        $refusal = $this->refusal($preset, ['music' => '/srv/volumes']);
        self::assertStringContainsString('because this deployment keeps its files in /srv/volumes/state/_data.', $refusal->problems['music']);
        self::assertNull($this->store->load(), 'A first start that is refused saves nothing.');
    }

    /** @return iterable<string, array{ProcessResult, string}> */
    public static function failedLooks(): iterable
    {
        yield 'Docker finds no folder' => [self::answer(125, '', 'docker: Error response from daemon: invalid mount config for type "bind": bind source path does not exist: /srv/music'), 'There is no folder /srv/music.'];
        yield 'an image from before the check' => [self::answer(1, '', 'Could not open input file: /app/bin/check-media-folders.php'), 'The Bånder images are too old to check a media folder. Update them.'];
        yield 'an old PHP that says so on its output' => [self::answer(1, 'Could not open input file: /app/bin/check-media-folders.php'), 'The Bånder images are too old to check a media folder. Update them.'];
        yield 'a dead network share' => [self::answer(-1, timedOut: true), '/srv/music does not answer.'];
        yield 'anything else' => [self::answer(125, '', 'docker: no space left on device'), 'Docker cannot open /srv/music. It says: docker: no space left on device'];
    }

    #[DataProvider('failedLooks')]
    public function testALookThatFailsNamesTheFolderAndChangesNothing(ProcessResult $look, string $reason): void
    {
        $this->saveRunning([]);
        $refusal = $this->refusal($this->preset(static fn(array $arguments): ?ProcessResult => $arguments[0] === 'run' ? $look : null), ['music' => '/srv/music']);

        self::assertStringStartsWith($reason, $refusal->problems['music']);
        self::assertSame($look->timedOut ? ['container'] : [], $this->changes(), 'Only the container of a look that hangs is removed.');
        self::assertSame('running', $this->store->load()['phase']);
    }

    /** @return iterable<string, array{ProcessResult, string}> */
    public static function foldersThatAreMissingNow(): iterable
    {
        yield 'empty' => [self::answer(3, "/srv/music is empty.\n"), '/srv/music is empty.'];
        yield 'gone' => [self::answer(125, '', 'docker: bind source path does not exist: /srv/music'), 'There is no folder /srv/music. If it is on a drive or a network share, mount that first, for example with: sudo mount -a'];
        yield 'not answering' => [self::answer(-1, timedOut: true), '/srv/music does not answer. If it is on a network share, check that the computer that shares it is switched on; then mount the share again.'];
        yield 'refused by Docker' => [self::answer(125, '', 'docker: no space left on device'), 'Docker cannot open /srv/music. It says: docker: no space left on device'];
    }

    #[DataProvider('foldersThatAreMissingNow')]
    public function testASavedFolderThatIsMissingIsLeftOutAndTheRestStarts(ProcessResult $look, string $reason): void
    {
        $this->saveRunning(['music' => '/srv/music', 'films' => '/mnt/films']);
        $findings = $this->findings($this->preset(self::look('/srv/music', $look)), ['music' => '/srv/music', 'films' => '/mnt/films']);

        self::assertEquals(new MediaFolderFindings(unreadable: ['music' => $reason]), $findings);
    }

    /** What protects the computer itself holds for every folder, however long it was in use. */
    public function testASavedFolderThatMayNotBeMountedRefusesTheStart(): void
    {
        foreach ([
            '/srv/music leads to another folder.' => ['/srv/music', self::look('/srv/music', self::answer(4, "/srv/music leads to another folder.\n"))],
            'Docker or Linux on this computer is too old' => ['/srv/music', self::look('/srv/music', self::answer(125, '', "docker: unexpected key 'bind-recursive'"))],
            'The Bånder images are too old to check a media folder.' => ['/srv/music', self::look('/srv/music', self::answer(1, '', 'Could not open input file: x'))],
            '/home/anna is a whole home' => ['/home/anna', null],
            '/mnt/fast cannot be a media folder, because Docker keeps its files' => ['/mnt/fast', null],
        ] as $reason => [$folder, $answer]) {
            $this->commands = [];
            $this->saveRunning(['music' => $folder]);
            $refusal = $this->refusal($this->preset($answer), ['music' => $folder]);

            self::assertStringStartsWith($reason, $refusal->problems['music']);
            self::assertSame([], $this->changes());
            self::assertSame('running', $this->store->load()['phase']);
        }
    }

    public function testAnotherPathUnderASavedNameIsANewFolder(): void
    {
        $this->saveRunning(['music' => '/srv/music']);
        $refusal = $this->refusal($this->preset(self::look('/srv/other', self::answer(3, 'empty'))), ['music' => '/srv/other']);
        self::assertSame(['music' => 'empty'], $refusal->problems);
    }

    public function testASavedFolderThatHoldsMoreThanMediaIsNamedAndServed(): void
    {
        $this->saveRunning(['music' => '/srv/music']);
        $findings = $this->findings($this->preset(self::look('/srv/music', self::answer(0, "/srv/music holds private keys.\n"))), ['music' => '/srv/music']);
        self::assertEquals(new MediaFolderFindings(warnings: ['music' => '/srv/music holds private keys.']), $findings);
    }

    /** @param array<array-key,string> $folders */
    private function findings(Preset $preset, array $folders): MediaFolderFindings
    {
        return new \ReflectionMethod(Preset::class, 'assertMediaFolders')->invoke($preset, self::configuration($folders), 'sha256:' . str_repeat('a', 64), ApplicationLayout::load(), $this->store->load());
    }

    /** The library's folder is then missing in both containers, which the scan takes for a drive that is not connected. */
    public function testAFolderThatIsLeftOutIsMountedNowhereAndStaysInTheConfiguration(): void
    {
        ['mediaFolders' => $folders, 'leftOut' => $leftOut, 'mounted' => $mounted] = AtomicFile::readJson(dirname(__DIR__, 3) . '/tests/Fixtures/Library/left-out-media-folder.json');
        $served = self::configuration($folders)->withoutMediaFolders($leftOut);
        $layout = ApplicationLayout::load();
        $targets = static fn(array $mounts): array => array_column($mounts, 'target')
            |> (static fn(array $paths): array => preg_grep('~\A/(?:media|storage/media)(?:/|\z)~', $paths) ?: [])
            |> array_values(...);
        $workers = $targets(Renderer::mediaMounts($served, $layout));
        $images = array_fill_keys(Configuration::IMAGE_ROLES, ['id' => 'sha256:' . str_repeat('a', 64)]);
        $web = $targets(Renderer::render($served, $images, $layout, self::profile(), '', 'owner')['services']['web']['volumes']);
        sort($workers);
        sort($web);
        self::assertSame([$mounted, $mounted], [$workers, $web]);
    }

    public function testAStartSavesWhatItLeavesOutAndRendersTheRest(): void
    {
        ['mediaFolders' => $folders, 'leftOut' => $leftOut] = AtomicFile::readJson(dirname(__DIR__, 3) . '/tests/Fixtures/Library/left-out-media-folder.json');
        $profile = json_encode(self::profile()->toArray(), JSON_THROW_ON_ERROR);
        // The lifecycle fixture plays the helper containers; this adds the images, the looks and Compose.
        file_put_contents($this->directory . '/docker', "#!/usr/bin/env php\n<?php\n" . '$arguments = array_slice($_SERVER["argv"], 3);'
            . 'if ($arguments[0] === "image") { echo in_array("--format", $arguments, true) ? ' . var_export('sha256:' . str_repeat('a', 64), true) . ' : ' . var_export(json_encode([self::image()], JSON_THROW_ON_ERROR), true) . '; exit(0); }'
            . 'if ($arguments[0] === "run") { $films = str_ends_with($arguments[array_key_last($arguments)], "=/mnt/nas/films"); echo $films ? ' . var_export($leftOut['films'], true) . ' : ""; exit($films ? 3 : 0); }'
            . 'if ($arguments[0] === "compose") { exit(0); }'
            . 'if (in_array($arguments[0], ["network", "volume"], true)) { exit(1); }'
            . 'require ' . var_export(dirname(__DIR__, 3) . '/tests/Support/Tooling/Fixtures/development-lifecycle-docker.php', true) . ';');
        chmod($this->directory . '/docker', 0700);
        AtomicFile::writeJson($this->directory . '/daemon.json', ['daemonId' => 'owned-daemon', 'stdout' => $profile]);
        $this->saveRunning($folders);
        $target = new Target($this->directory . '/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $this->store->save(['target' => $target->toArray()] + $this->store->load());
        $executor = new EngineExecutor(ExecutionContext::bounded(60, getenv()));
        try {
            new Preset($this->store, new Client($executor, $target, getenv()), $executor, getenv())->start(self::configuration($folders));
            self::fail('This daemon takes no volume.');
        } catch (CommandFailure) {
            // The start ends after it saved what it is going to run.
        } finally {
            $executor->close();
        }

        $state = $this->store->load();
        self::assertSame('starting', $state['phase']);
        self::assertSame($leftOut, $state['mediaFoldersLeftOut']);
        self::assertEquals($folders, $state['configuration']['mediaFolders'], 'The next start knows the folder.');
        $compose = AtomicFile::readJson($state['composeFile']);
        $binds = array_filter($compose['services']['web']['volumes'], static fn(array $mount): bool => str_starts_with($mount['target'], '/media/'));
        self::assertSame(['/srv/music'], array_column($binds, 'source'));
    }

    public function testALookTellsWhichFoldersAreBackWithoutTouchingTheServer(): void
    {
        $this->saveRunning(['music' => '/srv/music', '2024' => '/mnt/films', 'films' => '/mnt/nas'], ['2024' => 'empty', 'films' => 'gone']);
        $saved = $this->store->load();
        $seen = $this->preset(self::look('/mnt/nas', self::answer(3, 'still empty')))->lookAtMediaFolders();

        self::assertSame(['returned' => ['2024'], 'mediaFoldersLeftOut' => ['films' => 'still empty']], $seen);
        self::assertSame([], $this->changes());
        self::assertSame($saved, $this->store->load());
        $looks = array_filter($this->commands, static fn(array $command): bool => $command[0] === 'run');
        self::assertCount(2, $looks, 'The folders that are served are left alone.');
    }

    public function testALookWithNothingLeftOutAsksDockerNothing(): void
    {
        $this->saveRunning(['music' => '/srv/music']);
        self::assertSame(['returned' => [], 'mediaFoldersLeftOut' => []], $this->preset()->lookAtMediaFolders());
        self::assertSame([], $this->commands);
    }

    /** Between the look and the start the drive can be gone again. */
    public function testAStartForReturnedFoldersNeedsOneThatIsBack(): void
    {
        $folders = ['music' => '/srv/music', 'films' => '/mnt/films'];
        $this->saveRunning($folders, ['films' => '/mnt/films is empty.']);
        $report = $this->preset(self::look('/mnt/films', self::answer(3, 'empty again')))->start(self::configuration($folders), forReturnedFolders: true);
        self::assertSame(['films' => '/mnt/films is empty.'], $report['mediaFoldersLeftOut']);
        self::assertSame('running', $report['phase']);
        self::assertSame([], $this->changes());

        // Another folder that is missing now does not hold this one back.
        try {
            $this->preset(self::look('/srv/music', self::answer(3, 'empty')))->start(self::configuration($folders), forReturnedFolders: true);
        } catch (\RuntimeException) {
            // This daemon holds no profile, so the start ends after the stop.
        }
        self::assertContains('compose down', $this->changes());
    }

    /** A look can take a minute for a dead share, and a health check needs the lock every few seconds. */
    public function testALookNeedsNoLockAndNoOperatorAsksForIt(): void
    {
        $this->saveRunning([]);
        $lock = $this->store->lock();
        try {
            self::assertSame([], Preset::execute(Preset::LOOK, $this->directory, null, dirname(__DIR__, 3), getenv())['returned']);
            try {
                Preset::execute('status', $this->directory, null, dirname(__DIR__, 3), getenv());
                self::fail('The status was read without the lock.');
            } catch (\RuntimeException $error) {
                self::assertSame('Wait for another operation on this instance to finish.', $error->getMessage());
            }
        } finally {
            $lock->release();
        }
        $this->expectException(\InvalidArgumentException::class);
        Preset::main([Preset::LOOK, '--state', $this->directory], dirname(__DIR__, 3), []);
    }

    public function testFoldersMayChangeBetweenStarts(): void
    {
        $this->saveRunning(['music' => '/srv/music']);
        try {
            $this->preset()->start(self::configuration(['music' => '/srv/music', 'films' => '/mnt/films']));
        } catch (MediaFoldersRefused $refusal) {
            self::fail($refusal->getMessage());
        } catch (\Throwable) {
            // This daemon holds no profile, so the start ends after the stop.
        }
        self::assertSame('compose down', $this->changes()[0]);
        self::assertSame('stopped', $this->store->load()['phase']);
    }

    public function testAStartWithoutFoldersAsksNothingAboutThem(): void
    {
        $this->saveRunning([]);
        try {
            $this->preset()->start(self::configuration([]));
        } catch (\Throwable) {
            // This daemon holds no profile, so the start ends after the stop.
        }
        $before = array_slice($this->commands, 0, (int) array_find_key($this->commands, static fn(array $command): bool => in_array('down', $command, true)));
        self::assertSame([], array_filter($before, static fn(array $command): bool => $command[0] === 'run' || in_array('exec', $command, true)));
    }

    /** @return iterable<string, array{array<string,mixed>, array<string,mixed>, bool}> */
    public static function webMounts(): iterable
    {
        yield 'as asked for' => [[], [], true];
        yield 'writable' => [['RW' => true], [], false];
        yield 'another folder' => [['Source' => '/srv/other'], [], false];
        yield 'shared with the host' => [['Propagation' => 'rshared'], [], false];
        yield 'not there' => [['Destination' => '/media/other'], [], false];
        yield 'a drive inside it left writable' => [[], ['BindOptions' => ['Propagation' => 'rprivate', 'ReadOnlyNonRecursive' => true]], false];
        yield 'read-only for the folder alone' => [[], ['BindOptions' => ['Propagation' => 'rprivate']], false];
    }

    /**
     * @param array<string,mixed> $mount
     * @param array<string,mixed> $request
     */
    #[DataProvider('webMounts')]
    public function testAWebServerThatCouldWriteToAFolderIsStopped(array $mount, array $request, bool $accepted): void
    {
        $this->saveRunning([]);
        $web = json_encode([[
            'Mounts' => [array_replace(['Type' => 'bind', 'Source' => '/srv/music', 'Destination' => '/media/music', 'Mode' => '', 'RW' => false, 'Propagation' => 'rprivate'], $mount)],
            'HostConfig' => ['Mounts' => [array_replace(['Type' => 'bind', 'Source' => '/srv/music', 'Target' => '/media/music', 'ReadOnly' => true,
                'BindOptions' => ['Propagation' => 'rprivate', 'ReadOnlyForceRecursive' => true]], $request)]],
        ]], JSON_THROW_ON_ERROR);
        $preset = $this->preset(static fn(array $arguments): ?string => match (true) {
            in_array('ps', $arguments, true) => 'web-container',
            $arguments === ['container', 'inspect', 'web-container'] => $web,
            default => null,
        });
        $refused = null;
        try {
            new \ReflectionMethod(Preset::class, 'startEdgeServices')->invoke($preset, self::configuration(['music' => '/srv/music']));
        } catch (\RuntimeException $error) {
            $refused = $error->getMessage();
        }

        self::assertSame($accepted ? null : 'Docker did not keep /srv/music and the drives inside it safe from changes, so the web server was stopped. Update Docker, or remove the folder from the configuration.', $refused);
        self::assertSame($accepted ? ['compose up', 'container'] : ['compose up', 'container', 'compose stop'], $this->changes());
    }

    /** The rule counts folders before the stop; the worker operator refuses a longer manifest only after it. */
    public function testAsManyFoldersAsTheRuleAdmitsFitTheLargestWorkerManifest(): void
    {
        $name = 'b' . str_repeat('x', 40);
        $volumes = [];
        foreach (Configuration::VOLUME_ROLES as $role) {
            $volumes[$role] = str_pad($role, 128, 'v');
        }
        $folders = [];
        for ($number = 0; $number < 60; ++$number) {
            // JSON writes each of these letters in six bytes.
            $folders['f' . $number] = '/日本の音楽/' . $number;
        }
        $layout = ApplicationLayout::load();
        $folders = array_slice($folders, 0, array_search(array_key_first(MediaFolders::problems($folders, $layout->root)), array_keys($folders), true));
        self::assertGreaterThan(20, count($folders));
        $configuration = Configuration::fromArray([...PresetDeploymentTest::configuration(), 'name' => $name, 'volumes' => $volumes, 'mediaFolders' => $folders]);
        $deployment = new DeploymentProfile(webWorkers: 16, doctrinePoolSlots: 16, ordinaryConsumerLimit: 4, videoEncoderSlots: 50, audioEncoderSlots: 10, phpHeapMiB: 512, hardware: new HardwareEncoder('vaapi', '/dev/dri/' . str_repeat('r', 100)));
        $workers = $this->store->workers();
        $record = null;
        $runner = new WorkerCommandExecutor(static fn(array $arguments): string => match (true) {
            in_array('info', $arguments, true) => '{"ID":"daemon"}',
            in_array('volume', $arguments, true) && in_array('create', $arguments, true) => $arguments[array_key_last($arguments)],
            default => '',
        });
        copy(dirname(__DIR__, 3) . '/tests/Support/Tooling/Fixtures/development-lifecycle-docker.php', $this->directory . '/docker');
        chmod($this->directory . '/docker', 0700);
        AtomicFile::writeJson($this->directory . '/daemon.json', ['daemonId' => 'daemon']);
        new Lifecycle($workers, $runner, getenv())->prepare($record, new WorkerConfiguration(
            namespace: $name,
            target: ['daemonId' => 'daemon'] + new Target($this->directory . '/docker', 'unix:///var/run/docker.sock', 'daemon', null, null)->toArray(),
            network: $name . '-private',
            workerImage: 'sha256:' . str_repeat('a', 64),
            operatorImage: 'sha256:' . str_repeat('b', 64),
            layout: $layout,
            runtimeEnvironment: Renderer::workerEnvironment($configuration, self::profile()),
            sourceMountPolicy: 'production',
            mediaMounts: Renderer::mediaMounts($configuration, $layout),
            resourceLabels: [],
            profile: ImageProfile::fromArray(['version' => 2, 'deployment' => json_decode($deployment->toJson(), true, flags: JSON_THROW_ON_ERROR),
                'autoscaling' => ['minimumConcurrency' => 1, 'maximumConcurrency' => 4], 'runtime' => ['phpHeapMiB' => 512, 'scheduledConsoleMiB' => 1048576]]),
            deviceGroup: 4_294_967_294,
            logVolume: $name . '-logs',
            kernelCacheVolume: $name . '-kernel-cache',
        ));
        $bytes = filesize($record['directory'] . '/manifest.json');
        self::assertGreaterThan(MediaFolders::MANIFEST_BYTES, $bytes);
        self::assertLessThanOrEqual(8192, $bytes);
    }
}
