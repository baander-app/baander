<?php

declare(strict_types=1);

namespace Baander\Deployment;

use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\Images\ImageSelection;
use Baander\Core\EnvironmentVariable;
use Baander\Core\MediaFolders;
use Baander\Configuration\Sources\JsonDocument;
use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\ResolvedImage;
use Baander\Containers\Docker\Target;
use Baander\Containers\Docker\TargetResolver;
use Baander\Filesystem\AtomicFile;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Containers\Resources\DisposableContainer;
use Baander\Containers\Resources\ResourceLedger;
use Baander\Deployment\Presets\StateStore;
use Baander\Deployment\Presets\Configuration as PresetConfiguration;
use Baander\Deployment\Presets\EdgeNetwork;
use Baander\Deployment\Presets\EdgeSubnet;
use Baander\Deployment\Presets\GeneratedSecrets;
use Baander\Deployment\Presets\Generator;
use Baander\Deployment\Presets\MediaFolderCheck;
use Baander\Deployment\Presets\MediaFolderFindings;
use Baander\Deployment\Presets\MediaFolderNotice;
use Baander\Deployment\Presets\MediaFoldersRefused;
use Baander\Deployment\Presets\RedisCredentials;
use Baander\Deployment\Workers\KillOrder;
use Baander\Deployment\Profiles\ImageProfile;
use Baander\Deployment\Database\MigrationProgress;
use Baander\Deployment\Database\PostgresConfiguration;
use Baander\Deployment\Database\Pooler;
use Baander\Deployment\Database\PostgresSettings;
use Baander\Deployment\Observability\LogCollection;
use Baander\Deployment\Presets\Renderer;
use Baander\Deployment\Workers\Lifecycle;
use Baander\Deployment\Workers\Configuration as WorkerConfiguration;
use Baander\Deployment\Profiles\ContainerMeasurement;

final readonly class Preset
{
    /** A helper's `php -r` tail that runs the script named by its first argument as if PHP had been started on it. */
    private const string REQUIRE_SCRIPT = 'array_shift($argv); $_SERVER["argv"] = $argv; $_SERVER["argc"] = count($argv); $_SERVER["SCRIPT_FILENAME"] = $_SERVER["SCRIPT_NAME"] = $_SERVER["PHP_SELF"] = $argv[0]; require $argv[0];';

    /** The application image's health check asks a web server; a one-shot helper from that image runs none, so it starts without the check. */
    private const string NO_HEALTHCHECK = '--no-healthcheck';

    private const string USAGE = 'Use render|start|stop|status|pull --state ABSOLUTE_DIRECTORY [--config FILE], start and stop also with --workers-removed, or generate --size GIGABYTES --capability remux|transcode [--name NAME] [--origin ORIGIN] [--address IP] [--port PORT] [--output FILE].';

    /** The actions on a saved or first deployment that read the private configuration. */
    private const array ACTIONS = ['render', 'start', 'stop', 'status', 'pull'];

    /** Looks at the folders a deployment runs without; a controller asks, never an operator. */
    public const string LOOK = 'look-at-media-folders';

    /** The images built from the application's source. */
    private const array APPLICATION_ROLES = ['application', 'worker', 'operator'];

    /**
     * @param array<string,string> $environment
     * @param (\Closure(string): void)|null $notice Takes a line for the operator; standard error when null, so standard output stays the JSON report.
     */
    public function __construct(
        private StateStore $store,
        private Client $docker,
        private CommandExecutor $executor,
        private array $environment,
        private float $cleanupSeconds = 120.0,
        private ?\Closure $notice = null,
    ) {}

    /** @param list<string> $arguments
     * @param array<string,string> $environment
     */
    public static function main(array $arguments, string $source, array $environment): int
    {
        $action = array_shift($arguments);
        if ($action === 'generate') {
            return self::generate($arguments);
        }
        $options = [];
        $workersRemoved = in_array($action, ['start', 'stop'], true) && in_array('--workers-removed', $arguments, true);
        if ($workersRemoved) {
            $arguments = array_filter($arguments, static fn(string $argument): bool => $argument !== '--workers-removed') |> array_values(...);
        }
        while ($arguments !== []) {
            $key = array_shift($arguments);
            $value = array_shift($arguments);
            if (!in_array($key, ['--config', '--state'], true) || !is_string($value) || $value === '' || isset($options[$key])) {
                throw new \InvalidArgumentException(self::USAGE);
            }
            $options[$key] = $value;
        }
        if (!in_array($action, self::ACTIONS, true) || !isset($options['--state'])
            || (in_array($action, ['render', 'start', 'pull'], true) && !isset($options['--config']))) {
            throw new \InvalidArgumentException(self::USAGE);
        }
        $result = self::execute($action, $options['--state'], $options['--config'] ?? null, $source, $environment, $workersRemoved);
        fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        if ($action === 'start' && isset($result['mediaFoldersLeftOut'])) {
            fwrite(STDERR, MediaFolderNotice::leftOut($result['mediaFoldersLeftOut'], MediaFolderNotice::removalFromConfiguration(...)) . "\nRun this command again once they can be read.\n");
        }
        if (isset($result['mediaFolderWarnings'])) {
            fwrite(STDERR, MediaFolderNotice::warnings($result['mediaFolderWarnings']) . "\n");
        }
        return 0;
    }

    /**
     * Runs one deployment action with its own executor and state lock. A fresh process per action
     * lets a container controller stop a deployment after SIGTERM, which interrupts an executor.
     *
     * @param array<string,string> $environment
     * @param bool $workersRemoved for a start or stop: the operator states that the worker containers were removed outside Baander
     * @param bool $forReturnedFolders for a start: leave a running deployment alone unless it gets back a media folder it runs without
     * @return array<string,mixed>
     */
    public static function execute(string $action, string $stateDirectory, ?string $configFile, string $source, array $environment, bool $workersRemoved = false, bool $forReturnedFolders = false): array
    {
        if (!in_array($action, [...self::ACTIONS, self::LOOK], true)
            || (in_array($action, ['render', 'start', 'pull'], true) && ($configFile === null || $configFile === ''))) {
            throw new \InvalidArgumentException(self::USAGE);
        }
        $store = new StateStore($stateDirectory);
        $lock = $action === self::LOOK ? null : $store->lock();
        try {
            $tooling = ToolingConfiguration::forRepository($source, $environment);
            $executor = new EngineExecutor(new ExecutionContext($environment));
            try {
                $saved = $store->load();
                $target = $saved === null
                    ? new TargetResolver($executor, $environment)->resolve($tooling->docker, $store->directory . '/transport')
                    : Target::fromArray($saved['target']);
                $preset = new self($store, new Client($executor, $target, $environment), $executor, $environment, $tooling->budgets->seconds('cleanup'));
                $presetConfiguration = in_array($action, ['render', 'start', 'pull'], true)
                    ? PresetConfiguration::fromArray(JsonDocument::read($configFile))
                    : null;
                if (!in_array($action, ['status', self::LOOK], true)) {
                    // Helpers of an action that was killed. Their receipts would refuse this one.
                    ResourceLedger::recoverInterrupted(ResourceLedger::receipts($store->directory), $environment, $tooling->budgets->seconds('cleanup'));
                }
                return match ($action) {
                    'render' => $preset->render($presetConfiguration),
                    'start' => $preset->start($presetConfiguration, $workersRemoved, $forReturnedFolders),
                    'stop' => $preset->stop($workersRemoved),
                    'status' => $preset->status(),
                    'pull' => $preset->pull($presetConfiguration),
                    self::LOOK => $preset->lookAtMediaFolders(),
                };
            } finally {
                $executor->close();
            }
        } finally {
            $lock?->release();
        }
    }

    /** Generates a preset from the ladder for the host's memory size and prints it, or writes it to an absolute output path.
     * @param list<string> $arguments
     */
    private static function generate(array $arguments): int
    {
        $options = [];
        while ($arguments !== []) {
            $key = array_shift($arguments);
            $value = array_shift($arguments);
            if (!in_array($key, ['--size', '--capability', '--name', '--origin', '--address', '--port', '--output'], true) || !is_string($value) || $value === '' || isset($options[$key])) {
                throw new \InvalidArgumentException('Use generate --size GIGABYTES --capability remux|transcode [--name NAME] [--origin ORIGIN] [--address IP] [--port PORT] [--output FILE].');
            }
            $options[$key] = $value;
        }
        if (!isset($options['--size'], $options['--capability']) || preg_match('/^[1-9][0-9]*$/D', $options['--size']) !== 1) {
            throw new \InvalidArgumentException('Generate requires --size as whole gigabytes and --capability as remux or transcode.');
        }
        $preset = Generator::preset(
            (int) $options['--size'],
            $options['--capability'],
            $options['--name'] ?? null,
            $options['--origin'] ?? Generator::DEFAULT_ORIGIN,
            $options['--address'] ?? Generator::DEFAULT_ADDRESS,
            (int) ($options['--port'] ?? Generator::DEFAULT_PORT),
        );
        $json = Generator::encode($preset);
        if (!isset($options['--output'])) {
            fwrite(STDOUT, $json);

            return 0;
        }
        if (!str_starts_with($options['--output'], '/')) {
            throw new \InvalidArgumentException('Generate requires an absolute --output path.');
        }
        AtomicFile::write($options['--output'], $json);

        return 0;
    }

    /**
     * @param array{images: array<string,ResolvedImage>, layout: ApplicationLayout, revision: string}|null $release the configuration's images when the caller has resolved them
     * @param MediaFolderFindings|null $findings those of the configuration's media folders when the caller has looked at them
     * @return array<string,mixed>
     */
    public function render(PresetConfiguration $configuration, ?array $release = null, ?MediaFolderFindings $findings = null): array
    {
        $configuration->assertSuppliedSecretsDeployable();
        $previous = $this->store->load();
        if ($previous !== null && !in_array($previous['phase'] ?? null, ['prepared', 'stopped'], true)) {
            throw new \RuntimeException('Stop the saved deployment before rendering its replacement.');
        }
        if ($previous !== null) {
            self::assertSameDeployment($previous, $configuration);
        }
        $configuration = $this->resolveSecrets($configuration);
        KillOrder::assertApplicable($this->docker->validateIdentity());
        $this->docker->requireCompose();
        $owner = $previous['owner'] ?? random_bytes(16) |> bin2hex(...);
        ['images' => $images, 'layout' => $layout, 'revision' => $revision] = $release ?? $this->release($configuration);
        $leftOut = ($findings ?? $this->assertMediaFolders($configuration, $images['application']->id, $layout, $previous))->unreadable;
        $profile = null;
        foreach (self::APPLICATION_ROLES as $role) {
            $measurement = $this->measurement($configuration->name, $owner, 'profile-' . $role, $images[$role]->id);
            $candidate = ImageProfile::resolve(
                $this->docker,
                $images[$role]->id,
                $layout,
                $configuration->profileSettings(),
                $this->store->directory . '/profile-' . $role . '.json',
                $this->environment,
                $this->cleanupSeconds,
                $measurement,
            );
            if ($profile !== null && $profile->fingerprint() !== $candidate->fingerprint()) {
                throw new \RuntimeException('Application, worker and operator images disagree on the deployment profile.');
            }
            $profile = $candidate;
        }
        $images = array_map(static fn(ResolvedImage $image): array => $image->toArray(), $images);
        $postgres = PostgresConfiguration::render($configuration->size['sharedBuffersMiB'], $configuration->size['workMemMiB'], Pooler::pools($profile->deployment));
        new PostgresSettings($postgres);
        LogCollection::credentials($this->store->directory . '/log-credentials');
        $compose = Renderer::render($configuration->withoutMediaFolders($leftOut), $images, $layout, $profile, $postgres, $owner, ['target' => $this->docker->target->toArray(), 'credentials' => $this->hostPath($this->store->directory . '/log-credentials'), 'boot' => random_bytes(16) |> bin2hex(...)]);
        $content = json_encode($compose, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $state = ['version' => 1, 'phase' => 'prepared', 'owner' => $owner, 'configuration' => $configuration->toArray(),
            'target' => $this->docker->target->toArray(), 'images' => $images, 'layout' => $layout->toArray(),
            'profile' => $profile->toArray(), 'profileFingerprint' => $profile->fingerprint(), 'sourceRevision' => $revision,
            'configurationVolumes' => array_unique([ ...($previous['configurationVolumes'] ?? []), ...array_column(Renderer::configurationFiles($configuration, $postgres), 'volume')]) |> array_values(...),
            'composeHash' => hash('sha256', $content), 'composeFile' => $this->store->directory . '/compose-' . hash('sha256', $content) . '.json', 'postgresConfiguration' => $postgres]
            + ($leftOut === [] ? [] : ['mediaFoldersLeftOut' => $leftOut]);
        AtomicFile::write($state['composeFile'], $content);
        $this->store->save($state);
        $this->docker->compose($configuration->name, $this->composeFile(), ['config', '--quiet']);
        return $this->report($state);
    }

    /**
     * The images the daemon holds for the configuration. The three that carry the application must
     * come from one source revision.
     *
     * @return array{images: array<string,ResolvedImage>, layout: ApplicationLayout, revision: string}
     */
    private function release(PresetConfiguration $configuration): array
    {
        $images = array_map(fn(ImageSelection $selection): ResolvedImage => $this->docker->resolveImage($selection, false), $configuration->images);
        $layouts = [];
        $revisions = [];
        foreach (self::APPLICATION_ROLES as $role) {
            $inspection = json_decode($this->docker->run(['image', 'inspect', $images[$role]->id])->stdout, true, flags: JSON_THROW_ON_ERROR);
            $layouts[$role] = ApplicationLayout::fromImage($inspection[0]);
            $revisions[$role] = $inspection[0]['Config']['Labels']['org.opencontainers.image.revision'] ?? '';
        }
        $revision = $revisions['application'];
        if (!is_string($revision) || $revision === '' || array_any($revisions, static fn(mixed $other): bool => $other !== $revision)) {
            throw new \RuntimeException('Application, worker and operator images must declare the same source revision.');
        }
        $layout = $layouts['application'];
        if (array_any($layouts, static fn(ApplicationLayout $other): bool => $other->toArray() !== $layout->toArray())) {
            throw new \RuntimeException('Application, worker and operator images disagree on the application layout.');
        }

        return ['images' => $images, 'layout' => $layout, 'revision' => $revision];
    }

    /**
     * The path the daemon resolves a state file through. A controller container passes the state
     * volume it mounts and the daemon resolves bind mounts against its own filesystem tree.
     */
    private function hostPath(string $path): string
    {
        $volume = $this->environment['BAANDER_STATE_VOLUME'] ?? '';
        $state = rtrim($this->store->directory, '/');
        if ($volume === '' || $path !== $state && !str_starts_with($path, $state . '/')) {
            return $path;
        }
        $inspection = $this->docker->run(['volume', 'inspect', $volume]);
        $document = json_decode($inspection->stdout, true, flags: JSON_THROW_ON_ERROR);
        $mountpoint = $document[0]['Mountpoint'] ?? null;
        if (!is_string($mountpoint) || !str_starts_with($mountpoint, '/')) {
            throw new \RuntimeException('The turnkey state volume has no daemon mount point.');
        }

        return rtrim($mountpoint, '/') . substr($path, strlen($state));
    }

    /**
     * Pulls every configured image explicitly, verifies that the daemon resolved each one to an
     * immutable identity and leaves the deployment unrendered and unstarted.
     *
     * @return array<string,mixed>
     */
    public function pull(PresetConfiguration $configuration): array
    {
        $this->docker->validateIdentity();
        $images = [];
        foreach ($configuration->images as $role => $selection) {
            $images[$role] = $this->docker->resolveImage($selection, true)->toArray();
        }
        return ['name' => $configuration->name, 'images' => $images];
    }

    /**
     * @param bool $workersRemoved the operator states that the containers of the saved workers were removed outside Baander
     * @param bool $forReturnedFolders leave the saved deployment alone unless it gets back a media folder it runs without
     * @return array<string,mixed>
     */
    public function start(PresetConfiguration $configuration, bool $workersRemoved = false, bool $forReturnedFolders = false): array
    {
        $configuration->assertSuppliedSecretsDeployable();
        $previous = $this->store->load();
        if ($previous !== null) {
            self::assertSameDeployment($previous, $configuration);
        }
        // Before the stop, so that a refused secret, image or media folder leaves a running deployment running.
        $configuration = $this->resolveSecrets($configuration);
        $release = $this->release($configuration);
        $findings = $this->assertMediaFolders($configuration, $release['images']['application']->id, $release['layout'], $previous);
        if ($forReturnedFolders && $previous !== null && array_diff_key($previous['mediaFoldersLeftOut'] ?? [], $findings->unreadable) === []) {
            return $this->report($previous);
        }
        if ($previous !== null) {
            // The prune that removed the workers can have removed the saved operator image too.
            $this->stop($workersRemoved, $workersRemoved ? $release['images']['operator']->id : null);
        }
        $this->render($configuration, $release, $findings);
        $configuration = $configuration->withoutMediaFolders($findings->unreadable);
        $state = $this->requiredState();
        $profile = ImageProfile::fromArray($state['profile']);
        $layout = ApplicationLayout::fromArray($state['layout']);
        $state['phase'] = 'starting';
        $this->store->save($state);
        $this->assertOwnedServices($state);
        $this->assertEdgeSubnetFree($configuration);
        $this->prepareVolumes($configuration, $state);
        $this->redisCredentials($configuration, $state);
        $this->docker->compose($configuration->name, $this->composeFile(), ['up', '-d', '--wait', 'postgres', RedisCredentials::SERVICE], timeout: 180);
        $this->poolerCredentials($configuration, $state);
        $this->docker->compose($configuration->name, $this->composeFile(), ['up', '-d', '--wait', Pooler::SERVICE], timeout: 180);
        $this->compileKernelCache($configuration, $state, $layout, $profile);
        $this->migrate($configuration, $state, $layout, $profile);
        $this->initializeSecrets($configuration, $state, $layout, $profile);
        $this->verifyPostgres($configuration, $state);
        $this->startEdgeServices($configuration);
        if ($configuration->announceAs !== null) {
            // Not awaited: another program on the host may hold the port, and the deployment serves without it.
            $this->docker->compose($configuration->name, $this->composeFile(), ['up', '-d', Renderer::LAN_DISCOVERY], timeout: 60);
        }
        $workers = $this->store->workers();
        $record = $workers->load();
        $lifecycle = new Lifecycle($workers, $this->executor, $this->environment);
        $lifecycle->prepare($record, new WorkerConfiguration(
            namespace: $configuration->name,
            target: $this->docker->target->toArray(),
            network: $configuration->name . '-private',
            workerImage: $state['images']['worker']['id'],
            operatorImage: $state['images']['operator']['id'],
            layout: $layout,
            runtimeEnvironment: Renderer::workerEnvironment($configuration, $profile),
            sourceMountPolicy: 'production',
            mediaMounts: Renderer::mediaMounts($configuration, $layout),
            resourceLabels: ['org.baander.preset' => $configuration->name, 'org.baander.preset.owner' => $state['owner']],
            profile: $profile,
            cleanupSeconds: $this->cleanupSeconds,
            deviceGroup: $configuration->hardwareGroup(),
            logVolume: $configuration->name . '-logs',
            kernelCacheVolume: self::kernelCacheVolume($configuration),
        ));
        $lifecycle->start($record);
        $lifecycle->ready($record);
        $state['phase'] = 'running';
        $this->store->save($state);
        return $this->report($state) + ($findings->warnings === [] ? [] : ['mediaFolderWarnings' => $findings->warnings]);
    }

    /**
     * Refuses a start for a folder that is new and cannot be read, or that may not be mounted at
     * all. A saved folder that cannot be read now is a finding, for the start to leave out.
     *
     * @param array<string,mixed>|null $previous
     */
    private function assertMediaFolders(PresetConfiguration $configuration, string $image, ApplicationLayout $layout, ?array $previous): MediaFolderFindings
    {
        if ($configuration->mediaFolders === []) {
            return new MediaFolderFindings();
        }
        $findings = $this->mediaFolderFindings($configuration->mediaFolders, $previous['configuration']['mediaFolders'] ?? [], $image, $layout);
        if ($findings->refused !== []) {
            throw new MediaFoldersRefused($findings->refused);
        }

        return $findings;
    }

    /**
     * @param array<array-key,string> $folders by name
     * @param array<array-key,string> $saved by name
     */
    private function mediaFolderFindings(array $folders, array $saved, string $image, ApplicationLayout $layout): MediaFolderFindings
    {
        $owners = array_filter([
            'Docker' => $this->docker->validateIdentity()['DockerRootDir'] ?? '',
            'this deployment' => $this->hostPath($this->store->directory),
            'this installation of Bånder' => $this->environment['BAANDER_INSTALL_DIR'] ?? '',
        ]);

        return new MediaFolderCheck($this->docker, $image, $layout)->findings($folders, $saved, $owners);
    }

    /**
     * Looks again at the folders that the deployment was started without. It changes nothing and
     * reads the saved state alone, so it needs no state lock, which health checks take meanwhile.
     *
     * @return array{returned:list<string>,mediaFoldersLeftOut:array<array-key,string>} the names of those that can be read, and why the others cannot
     */
    public function lookAtMediaFolders(): array
    {
        $state = $this->requiredState();
        $leftOut = $state['mediaFoldersLeftOut'] ?? [];
        if ($leftOut === []) {
            return ['returned' => [], 'mediaFoldersLeftOut' => []];
        }
        $folders = array_intersect_key($state['configuration']['mediaFolders'], $leftOut);
        $findings = $this->mediaFolderFindings($folders, $folders, $state['images']['application']['id'], ApplicationLayout::fromArray($state['layout']));
        $problems = $findings->refused + $findings->unreadable;
        $returned = array_diff_key($folders, $problems) |> array_keys(...);

        return ['returned' => array_map(strval(...), $returned), 'mediaFoldersLeftOut' => $problems];
    }

    private function stopWeb(PresetConfiguration $configuration): void
    {
        $seconds = max(40, Renderer::webStopGraceSeconds($configuration) + 5);
        $this->docker->compose($configuration->name, $this->composeFile(), ['stop', '--timeout', (string) $seconds, 'gateway', 'web'], timeout: 180 + $seconds);
    }

    /** Stops a web server whose media folders Docker mounted with less protection than Compose asked for. */
    private function assertWebCannotWrite(PresetConfiguration $configuration): void
    {
        if ($configuration->mediaFolders === []) {
            return;
        }
        $container = trim($this->docker->compose($configuration->name, $this->composeFile(), ['ps', '--quiet', 'web'])->stdout);
        $web = json_decode($this->docker->run(['container', 'inspect', $container])->stdout, true, flags: JSON_THROW_ON_ERROR)[0] ?? [];
        $mounted = array_column($web['Mounts'] ?? [], null, 'Destination');
        foreach (MediaFolders::mounts($configuration->mediaFolders) as ['source' => $folder, 'target' => $target]) {
            $mount = $mounted[$target] ?? [];
            if (($mount['Source'] ?? null) !== $folder || ($mount['RW'] ?? null) !== false || ($mount['Propagation'] ?? null) !== 'rprivate'
                || !MediaFolders::mountedReadOnly($folder, $target, $web['HostConfig']['Mounts'] ?? null)) {
                $this->stopWeb($configuration);
                throw new \RuntimeException('Docker did not keep ' . $folder . ' and the drives inside it safe from changes, so the web server was stopped. Update Docker, or remove the folder from the configuration.');
            }
        }
    }

    /**
     * @param bool $workersRemoved the operator states that the worker containers were removed outside Baander
     * @param string|null $operatorImage the image whose operator retires removed workers; the saved one when null
     * @return array<string,mixed>
     */
    public function stop(bool $workersRemoved = false, ?string $operatorImage = null): array
    {
        $state = $this->requiredState();
        $this->validateSaved($state);
        $configuration = PresetConfiguration::fromArray($state['configuration']);
        $this->assertOwnedServices($state);
        $workers = $this->store->workers();
        $record = $workers->load();
        $lifecycle = new Lifecycle($workers, $this->executor, $this->environment);
        if ($workersRemoved) {
            $lifecycle->assertRemoved($record);
        }
        $state['phase'] = 'stopping';
        $this->store->save($state);
        if ($record !== null) {
            if ($workersRemoved) {
                // What removed the workers can have removed the database the operator writes to.
                $this->docker->compose($configuration->name, $this->composeFile(), ['up', '-d', '--wait', 'postgres', Pooler::SERVICE], timeout: 180);
                $lifecycle->retireRemoved($record, $operatorImage ?? $state['images']['operator']['id']);
            } else {
                $lifecycle->retire($record);
            }
        }
        // Compose's timeout replaces each container's stop grace: the 40 s the other services have
        // always had, or 5 s beyond web's grace when that is longer.
        $stopTimeout = max(40, Renderer::webStopGraceSeconds($configuration) + 5);
        $this->docker->compose($configuration->name, $this->composeFile(), ['down', '--timeout', (string) $stopTimeout], timeout: 180 + $stopTimeout);
        $state['phase'] = 'stopped';
        $this->store->save($state);
        return $this->report($state);
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        $state = $this->requiredState();
        $this->validateSaved($state);
        $result = $this->report($state);
        $workers = $this->store->workers();
        $result['workersRunning'] = new Lifecycle($workers, $this->executor, $this->environment)->running($workers->load());
        $configuration = PresetConfiguration::fromArray($state['configuration']);
        $output = trim($this->docker->compose($configuration->name, $this->composeFile(), ['ps', '--all', '--format', 'json'])->stdout);
        $services = json_decode($output, true);
        if (!is_array($services)) {
            $services = $output === '' ? [] : array_map(static fn(string $line): mixed => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", $output));
        } elseif (!array_is_list($services)) {
            $services = [$services];
        }
        $result['services'] = $services;
        return $result;
    }

    /**
     * The configuration with every secret and password it leaves out: the one kept in the
     * state directory, or a generated one. Whether the installation is new is the database
     * volume's to say, never the state directory's: a state directory lost over a live
     * database must not bring fresh secrets to it. The saved configuration says which value
     * the deployment last used, so a kept one it has since left behind is refused.
     */
    private function resolveSecrets(PresetConfiguration $configuration): PresetConfiguration
    {
        $missing = $configuration->missingSecrets();
        if ($missing !== []) {
            $state = $this->store->load();
            $lastUsed = $state['configuration']['environment'] ?? null;
            $secrets = new GeneratedSecrets($this->store->directory . '/generated-secrets');
            $resolved = $secrets->resolve($missing, $configuration->volumes['postgres'], $this->holdsVolume(...), is_array($lastUsed) ? array_filter($lastUsed, is_string(...)) : []);
            if ($resolved['generated'] !== []) {
                if (is_array($lastUsed)) {
                    // A start that fails before it renders is run again. It must then find the
                    // kept files to be what the saved configuration last used, or it is refused.
                    $state['configuration']['environment'] = array_intersect_key($resolved['secrets'], array_flip($resolved['generated'])) + $lastUsed;
                    $this->store->save($state);
                }
                $this->notify($secrets->notice($resolved['generated']));
            }
            $configuration = $configuration->withSecrets($resolved['secrets']);
        }
        $configuration->assertDeployable();

        return $configuration;
    }

    /**
     * Whether the captured daemon holds a volume of this name, whoever owns it. Only the
     * daemon's own "no such volume" answer counts as absent: an unreachable daemon read as
     * absent would pass for a new installation.
     */
    private function holdsVolume(string $name): bool
    {
        $this->docker->validateIdentity();
        $result = $this->docker->run(['volume', 'inspect', '--', $name], check: false);
        if ($result->exitCode === 0) {
            return true;
        }
        $message = trim($result->stderr);
        $escaped = preg_quote($name, '/');
        if ($result->exitCode === 1 && (preg_match('/^(?:Error response from daemon: )?get ' . $escaped . ': no such volume$/Di', $message) === 1
            || preg_match('/^(?:Error(?: response from daemon)?: )?No such volume: ' . $escaped . '$/Di', $message) === 1)) {
            return false;
        }
        throw new \RuntimeException('Cannot tell whether the volume ' . $name . ' exists: ' . $message);
    }

    private function notify(string $line): void
    {
        if ($this->notice === null) {
            fwrite(STDERR, $line . "\n");
        } else {
            ($this->notice)($line);
        }
    }

    /** @param array<string,mixed> $previous */
    private static function assertSameDeployment(array $previous, PresetConfiguration $configuration): void
    {
        if (($previous['configuration']['name'] ?? null) !== $configuration->name || ($previous['configuration']['volumes'] ?? null) != $configuration->volumes) {
            throw new \RuntimeException('Use a separate state directory for a different deployment or persistent volume inventory.');
        }
    }

    /** @param array<string,mixed> $state */
    private function validateSaved(array $state): void
    {
        if (($state['target'] ?? null) != $this->docker->target->toArray()
            || !hash_equals($state['composeHash'], hash_file('sha256', $this->composeFile()) ?: '')) {
            throw new \RuntimeException('Saved deployment target or configuration changed; preserve state for recovery.');
        }
        $this->docker->validateIdentity();
        $profile = ImageProfile::fromArray($state['profile']);
        if (($state['configuration']['capability'] ?? null) !== $profile->deployment['capability'] || !hash_equals($state['profileFingerprint'], $profile->fingerprint())) {
            throw new \RuntimeException('Saved deployment profile changed; preserve state for recovery.');
        }
    }

    /** @param array<string,mixed> $state */
    private function assertOwnedServices(array $state): void
    {
        $name = $state['configuration']['name'];
        $ids = preg_split('/\s+/', trim($this->docker->compose($name, $this->composeFile(), ['ps', '--all', '--quiet'])->stdout), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        if ($ids !== []) {
            $containers = json_decode($this->docker->run(['inspect', ...$ids])->stdout, true, flags: JSON_THROW_ON_ERROR);
            foreach ($containers as $container) {
                if (($container['Config']['Labels']['org.baander.preset.owner'] ?? null) !== $state['owner']) {
                    throw new \RuntimeException('Compose project contains a container owned by another deployment.');
                }
            }
        }
        foreach (['Private' => $name . '-private', 'Edge' => EdgeNetwork::name($name)] as $role => $networkName) {
            $network = $this->docker->run(['network', 'inspect', $networkName], check: false);
            if ($network->exitCode === 0) {
                $document = json_decode($network->stdout, true, flags: JSON_THROW_ON_ERROR);
                if (($document[0]['Labels']['org.baander.preset.owner'] ?? null) !== $state['owner']) {
                    throw new \RuntimeException($role . ' network is owned by another deployment.');
                }
            }
        }
    }

    /**
     * Starts the services on the edge network; Compose creates that network with them. A daemon that
     * cannot create IPv6 networks fails a dual-stack one here, so the failure names the setting that
     * renders it IPv4-only.
     *
     * Web must have its media folders as Compose was asked to mount them.
     */
    private function startEdgeServices(PresetConfiguration $configuration): void
    {
        try {
            // Recreating a running web container first waits out its stop grace.
            $this->docker->compose($configuration->name, $this->composeFile(), ['up', '-d', '--wait', 'log-agent', 'web', 'gateway'], timeout: 180 + Renderer::webStopGraceSeconds($configuration));
        } catch (CommandFailure $failure) {
            $edge = EdgeNetwork::name($configuration->name);
            if (!$configuration->edge->dualStack() || !str_contains($failure->getMessage(), 'failed to create network ' . $edge . ':')) {
                throw $failure;
            }
            throw new \RuntimeException(
                'Docker could not create the dual-stack edge network ' . $edge . '; if the daemon cannot create IPv6 networks, set network.ipv6 to false. ' . $failure->getMessage(),
                previous: $failure,
            );
        }
        $this->assertWebCannotWrite($configuration);
    }

    /**
     * Refuses an edge subnet, in either family, that shares addresses with another Docker network before
     * anything starts; the deployment's own edge network, whose ownership is already checked, is exempt.
     */
    private function assertEdgeSubnetFree(PresetConfiguration $configuration): void
    {
        $ids = $this->docker->run(['network', 'ls', '--quiet', '--no-trunc'])->stdout
            |> trim(...)
            |> (static fn(string $output): array => preg_split('/\s+/', $output, flags: PREG_SPLIT_NO_EMPTY) ?: []);
        $networks = $ids === [] ? [] : json_decode($this->docker->run(['network', 'inspect', ...$ids])->stdout, true, flags: JSON_THROW_ON_ERROR);
        $own = EdgeNetwork::name($configuration->name);
        $edges = array_filter(['network.subnet' => $configuration->edge->ipv4, 'network.subnet6' => $configuration->edge->ipv6]);
        foreach ($networks as $network) {
            if (($network['Name'] ?? null) === $own) {
                continue;
            }
            foreach ($network['IPAM']['Config'] ?? [] as $pool) {
                $subnet = $pool['Subnet'] ?? null;
                $setting = is_string($subnet) ? array_find_key($edges, static fn(EdgeSubnet $edge): bool => $edge->overlaps($subnet)) : null;
                if ($setting !== null) {
                    throw new \RuntimeException(sprintf(
                        'Docker network %s uses %s, which overlaps the edge subnet %s; set %s to a free range.',
                        $network['Name'] ?? 'unnamed',
                        $subnet,
                        $edges[$setting]->subnet,
                        $setting,
                    ));
                }
            }
        }
    }

    /** @param array<string,mixed> $state */
    private function prepareVolumes(PresetConfiguration $configuration, array $state): void
    {
        $files = Renderer::configurationFiles($configuration, $state['postgresConfiguration']);
        $volumes = $configuration->volumes + Renderer::derivedVolumes($configuration) + array_map(static fn(array $file): string => $file['volume'], $files);
        foreach ($volumes as $role => $name) {
            $inspection = $this->docker->run(['volume', 'inspect', $name], check: false);
            if ($inspection->exitCode === 0) {
                $document = json_decode($inspection->stdout, true, flags: JSON_THROW_ON_ERROR);
                if (($document[0]['Labels']['org.baander.preset.owner'] ?? null) !== $state['owner']) {
                    throw new \RuntimeException('Persistent volume is not owned by this saved deployment: ' . $name);
                }
            } else {
                $this->docker->run(['volume', 'create', '--label', 'org.baander.preset.owner=' . $state['owner'], '--label', 'org.baander.preset=' . $configuration->name, $name]);
            }
            if (isset($files[$role])) {
                $this->seedVolume($configuration, $state, $role, $name, '$path = "/seed/" . $argv[1]; if (file_put_contents($path, stream_get_contents(STDIN)) === false || !chmod($path, 0644)) { exit(1); }', [$files[$role]['name']], $files[$role]['content']);
                continue;
            }
            if (in_array($role, ['postgres', 'redis', 'pooler_credentials', 'redis_credentials', 'log_index', 'postgres_socket', 'docker_proxy'], true)) {
                continue;
            }
            // The logs volume keeps every boot's directory; each start removes the stale ones.
            $prune = $role === 'logs' ? "\n" . LogCollection::pruneBootsProgram() : '';
            $this->seedVolume($configuration, $state, $role, $name, 'if (!chown("/seed", "www-data") || !chgrp("/seed", "www-data")) { exit(1); }' . $prune, $prune === '' ? [] : ['/seed']);
        }
    }

    /** Runs a root helper without network access against one volume mounted at /seed.
     * @param array<string,mixed> $state
     * @param list<string> $arguments
     */
    private function seedVolume(PresetConfiguration $configuration, array $state, string $role, string $volume, string $program, array $arguments = [], ?string $input = null): void
    {
        $measurement = $this->measurement($configuration->name, $state['owner'], 'seed-' . str_replace('_', '-', $role), $state['images']['application']['id']);
        DisposableContainer::run($this->docker, $this->store->directory . '/seed-' . $role . '.json', [
            '--cgroupns', 'private', self::NO_HEALTHCHECK, '--network', 'none', '--user', '0:0', '--entrypoint', 'php', '--mount', 'type=volume,src=' . $volume . ',dst=/seed',
            $state['images']['application']['id'], '-r', $measurement['bootstrap'] . "\n" . $program, ...$arguments,
        ], $this->environment, $this->cleanupSeconds, input: $input, onCompletion: $measurement['onCompletion']);
    }

    /**
     * Creates the application role as a NOSUPERUSER owner of the database with the extensions
     * present, as the bootstrap superuser over PostgreSQL's local socket, and gives the database
     * roles and the pooler's auth file one SCRAM verifier each.
     *
     * @param array<string,mixed> $state
     */
    private function poolerCredentials(PresetConfiguration $configuration, array $state): void
    {
        $environment = $configuration->environment;
        $helper = Pooler::credentialsHelper(
            $state['images']['postgres']['id'],
            $configuration->name . '-private',
            $configuration->volumes['pooler_credentials'],
            $environment['DB_USERNAME'],
            $environment['DB_PASSWORD'],
            $environment['DB_DATABASE'],
            'postgres',
            Renderer::derivedVolumes($configuration)['postgres_socket'],
        );
        DisposableContainer::run($this->docker, $this->store->directory . '/pooler-credentials.json', [
            '--cgroupns', 'private', ...$helper['arguments'],
        ], array_replace($this->environment, $helper['environment']), $this->cleanupSeconds, timeout: 120, containerEnvironment: $helper['environment']);
    }

    /** Writes Redis's ACL file to its credentials volume and gives the data volume to Redis's user.
     * @param array<string,mixed> $state
     */
    private function redisCredentials(PresetConfiguration $configuration, array $state): void
    {
        $helper = RedisCredentials::helper(
            $state['images']['redis']['id'],
            $configuration->volumes['redis_credentials'],
            $configuration->volumes['redis'],
            $configuration->environment[EnvironmentVariable::REDIS_PASSWORD],
        );
        DisposableContainer::run($this->docker, $this->store->directory . '/redis-credentials.json', [
            '--cgroupns', 'private', ...$helper['arguments'],
        ], array_replace($this->environment, $helper['environment']), $this->cleanupSeconds, timeout: 120, containerEnvironment: $helper['environment']);
    }

    /**
     * Compiles the container once for this start into the cache volume that web, the helpers and
     * both worker units boot from; everything that boots a kernel starts after it.
     *
     * @param array<string,mixed> $state
     */
    private function compileKernelCache(PresetConfiguration $configuration, array $state, ApplicationLayout $layout, ImageProfile $profile): void
    {
        $measurement = $this->measurement($configuration->name, $state['owner'], 'kernel-cache', $state['images']['application']['id']);
        $environment = Renderer::environment($configuration, $profile);
        $arguments = ['--cgroupns', 'private', self::NO_HEALTHCHECK, '--network', 'none', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges',
            '--mount', 'type=volume,src=' . self::kernelCacheVolume($configuration) . ',dst=' . $layout->path('var/cache'), '--entrypoint', 'php'];
        foreach ($environment as $key => $_) {
            array_push($arguments, '--env', $key);
        }
        array_push($arguments, $state['images']['application']['id'], '-d', 'memory_limit=' . $profile->phpHeapMiB . 'M', '-r', $measurement['bootstrap'] . "\n" . self::REQUIRE_SCRIPT, $layout->path('bin/kernel-cache.php'));
        DisposableContainer::run($this->docker, $this->store->directory . '/kernel-cache.json', $arguments, array_replace($this->environment, $environment), $this->cleanupSeconds, timeout: 600, containerEnvironment: $environment, onCompletion: $measurement['onCompletion']);
    }

    /**
     * The migrations run until they end, without a limit, and the operator hears about them.
     *
     * @param array<string,mixed> $state
     */
    private function migrate(PresetConfiguration $configuration, array $state, ApplicationLayout $layout, ImageProfile $profile): void
    {
        $measurement = $this->measurement($configuration->name, $state['owner'], 'migration', $state['images']['application']['id']);
        $environment = self::migrationEnvironment($configuration, $profile);
        $arguments = self::privateHelperArguments($configuration, $layout, $environment);
        $program = $measurement['bootstrap'] . "\n" . self::REQUIRE_SCRIPT;
        array_push($arguments, $state['images']['application']['id'], '-d', 'memory_limit=' . $profile->phpHeapMiB . 'M', '-r', $program, $layout->path('bin/console'), 'doctrine:migrations:migrate', '--no-interaction');
        DisposableContainer::run(
            $this->docker,
            $this->store->directory . '/migration.json',
            $arguments,
            array_replace($this->environment, $environment),
            $this->cleanupSeconds,
            containerEnvironment: $environment,
            onCompletion: $measurement['onCompletion'],
            watch: new MigrationProgress(fn(string $sql): ?array => $this->queryPostgres($configuration, $sql, 10), $this->notify(...))->watch(),
        );
    }

    /**
     * Creates the access token key the configured signing mode reads when the secrets volume
     * lacks it: the secret file in `hmac`, the default, also beside an RSA key pair; the key
     * pair in `rsa`, also beside a secret file. The mode comes from the helper's environment,
     * which the console command it runs reads too.
     *
     * @param array<string,mixed> $state
     */
    private function initializeSecrets(PresetConfiguration $configuration, array $state, ApplicationLayout $layout, ImageProfile $profile): void
    {
        $measurement = $this->measurement($configuration->name, $state['owner'], 'secrets-bootstrap', $state['images']['application']['id']);
        $environment = self::helperEnvironment($configuration, $profile);
        $arguments = self::privateHelperArguments($configuration, $layout, $environment);
        $program = $measurement['bootstrap'] . "\n" . <<<'PHP'
$oauth = $argv[1] . '/config/secrets/oauth/';
[$files, $refusal] = getenv('OAUTH_ACCESS_TOKEN_SIGNING') === 'rsa'
    ? [[$oauth . 'private.key', $oauth . 'public.key'], "Incomplete OAuth key pair; preserve the secret volume for recovery.\n"]
    : [[$oauth . 'access-token.secret'], "The access token secret is not a regular file; preserve the secret volume for recovery.\n"];
if (array_any($files, static fn (string $file): bool => file_exists($file) || is_link($file))) {
    if (!array_all($files, static fn (string $file): bool => is_file($file) && !is_link($file))) {
        fwrite(STDERR, $refusal); exit(1);
    }
} else {
    $argv = [$argv[1] . '/bin/console', 'app:oauth:generate-keys', '--no-interaction'];
    $_SERVER['argv'] = $argv; $_SERVER['argc'] = count($argv);
    $_SERVER['SCRIPT_FILENAME'] = $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $argv[0];
    require $argv[0];
}
PHP;
        array_push($arguments, $state['images']['application']['id'], '-d', 'memory_limit=' . $profile->phpHeapMiB . 'M', '-r', $program, $layout->root);
        DisposableContainer::run($this->docker, $this->store->directory . '/secrets-bootstrap.json', $arguments, $this->environment, $this->cleanupSeconds, timeout: 120, containerEnvironment: $environment, onCompletion: $measurement['onCompletion']);
    }

    /** @return array<string,string> */
    private static function helperEnvironment(PresetConfiguration $configuration, ImageProfile $profile): array
    {
        return [...Renderer::environment($configuration, $profile), EnvironmentVariable::BAANDER_SHARED_KERNEL_CACHE => '1'];
    }

    /**
     * The helpers' environment with DATABASE_URL on PostgreSQL's own port. Through the pooler,
     * the migrations' server connection would stay in the application pool for web, holding
     * the catalog caches that building the schema filled; directly, its backend exits with
     * the helper.
     *
     * @return array<string,string>
     */
    private static function migrationEnvironment(PresetConfiguration $configuration, ImageProfile $profile): array
    {
        $database = $configuration->environment;
        return [...self::helperEnvironment($configuration, $profile), ...MigrationProgress::SESSION,
            EnvironmentVariable::DATABASE_URL => Pooler::directUrl($database['DB_USERNAME'], $database['DB_PASSWORD'], $database['DB_DATABASE'], 'postgres')];
    }

    private static function kernelCacheVolume(PresetConfiguration $configuration): string
    {
        return Renderer::derivedVolumes($configuration)['kernel_cache'];
    }

    /**
     * @param array<string,string> $environment
     * @return list<string>
     */
    private static function privateHelperArguments(PresetConfiguration $configuration, ApplicationLayout $layout, array $environment): array
    {
        $arguments = ['--cgroupns', 'private', self::NO_HEALTHCHECK, '--network', $configuration->name . '-private', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges',
            '--mount', 'type=volume,src=' . $configuration->volumes['secrets'] . ',dst=' . $layout->path('config/secrets'),
            '--mount', 'type=volume,src=' . self::kernelCacheVolume($configuration) . ',dst=' . $layout->path('var/cache'), '--entrypoint', 'php'];
        foreach ($environment as $key => $_) {
            array_push($arguments, '--env', $key);
        }
        return $arguments;
    }

    /** @return array{bootstrap:string,onCompletion:\Closure,path:string} */
    private function measurement(string $namespace, string $owner, string $action, string $image): array
    {
        return ContainerMeasurement::prepare(['directory' => $this->store->directory . '/helper-measurements/' . $owner,
            'namespace' => $namespace, 'boot_id' => $owner], $action, $image);
    }

    /** @return array<string,string> */
    public static function helperRoles(bool $coldStartup): array
    {
        if (!$coldStartup) {
            return ['rename-source' => 'application'];
        }
        return ['profile-application' => 'application', 'profile-worker' => 'worker', 'profile-operator' => 'operator',
            'verify-wrappers-application' => 'application', 'verify-wrappers-worker' => 'worker', 'verify-wrappers-operator' => 'operator',
            'seed-media' => 'application', 'seed-storage' => 'application', 'seed-conversions' => 'application',
            'seed-transcode-state' => 'application', 'seed-logs' => 'application', 'seed-secrets' => 'application', 'seed-postgres-configuration' => 'application',
            'seed-gateway-configuration' => 'application', 'seed-docker-proxy-configuration' => 'application', 'seed-kernel-cache' => 'application', 'kernel-cache' => 'application', 'migration' => 'application', 'secrets-bootstrap' => 'application'];
    }

    /** @param array<string,mixed> $state */
    private function verifyPostgres(PresetConfiguration $configuration, array $state): void
    {
        $settings = new PostgresSettings($state['postgresConfiguration']);
        $snapshot = $this->queryPostgres($configuration, $settings->verificationSql());
        if ($snapshot === null) {
            throw new \RuntimeException('PostgreSQL returned no effective configuration snapshot.');
        }
        AtomicFile::writeJson($this->store->directory . '/postgres-effective.json', $snapshot);
        $errors = $settings->verify($snapshot, Renderer::POSTGRES_CONFIG_PATH);
        if ($errors !== []) {
            throw new \RuntimeException('PostgreSQL effective settings differ: ' . implode('; ', $errors));
        }
    }

    /**
     * Runs SQL as the superuser over PostgreSQL's local socket.
     *
     * @return array<string,mixed>|null the last JSON object it wrote
     */
    private function queryPostgres(PresetConfiguration $configuration, string $sql, ?float $timeout = null): ?array
    {
        $output = $this->docker->compose($configuration->name, $this->composeFile(), ['exec', '-T', 'postgres', 'psql', '-X', '-A', '-t', '-v', 'ON_ERROR_STOP=1', '-U', Pooler::SUPERUSER, '-d', $configuration->environment['DB_DATABASE']], input: $sql, timeout: $timeout)->stdout;
        $row = null;
        foreach (explode("\n", $output) as $line) {
            if (str_starts_with(trim($line), '{')) {
                $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        }
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed> */
    private function requiredState(): array
    {
        return $this->store->load() ?? throw new \RuntimeException('Render or start a deployment in this state directory first.');
    }

    private function composeFile(): string
    {
        $path = $this->requiredState()['composeFile'];
        if (!is_string($path) || !str_starts_with($path, $this->store->directory . '/compose-') || str_contains(substr($path, strlen($this->store->directory) + 1), '/')) {
            throw new \RuntimeException('Invalid saved Compose path.');
        }
        return $path;
    }

    /** @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function report(array $state): array
    {
        $configuration = PresetConfiguration::fromArray($state['configuration']);
        return ['name' => $configuration->name, 'phase' => $state['phase'], 'capability' => $configuration->capability,
            'profileFingerprint' => $state['profileFingerprint'], 'origin' => $configuration->origin,
            'composeFile' => $this->composeFile(), 'redisMaxmemoryMiB' => $configuration->resources['redisMaxmemoryMiB'], 'dataVolumes' => $configuration->volumes, 'configurationVolumes' => $state['configurationVolumes']]
            + (isset($state['mediaFoldersLeftOut']) ? ['mediaFoldersLeftOut' => $state['mediaFoldersLeftOut']] : []);
    }
}
