<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Qualification;

use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\Sources\JsonDocument;
use Baander\Configuration\ToolingConfiguration;
use Baander\Deployment\Profiles\ContainerMeasurement;
use Baander\Deployment\Preset;
use Baander\Deployment\Presets\Configuration;
use Baander\Deployment\Presets\EdgeNetwork;
use Baander\Deployment\Presets\EdgeSubnet;
use Baander\Deployment\Presets\RedisCredentials;
use Baander\Deployment\Presets\StateStore;
use Baander\Deployment\Workers\Lifecycle;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\Containers\Docker\TargetResolver;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\FileLock;
use Baander\Filesystem\PrivateDirectory;
use Baander\DevQualification\Fixtures\Runtime;
use Baander\Process\Execution\RunningProcess;
use Baander\Containers\Resources\DisposableContainer;
use Baander\Containers\Resources\ImageLedger;
use Baander\Containers\Resources\ResourceKind;
use Baander\Containers\Resources\ResourceLedger;

final class Qualification
{
    private const float COLD_MINIMUM_SECONDS = 5.0;
    private const int POSTGRES_OUTAGE_SECONDS = 30;
    private const int RECOVERY_DEADLINE_SECONDS = 300;
    private const int HEALTH_DEADLINE_SECONDS = 120;
    /** The client address the forwarding probe claims; web must not charge the request to it. */
    private const string FORGED_CLIENT = '198.51.100.7';
    /** The port web's server listens on inside its container. */
    private const int WEB_PORT = 9501;
    /** Each edge address family's name in failures and the key of a container's address in Docker's network inspection. */
    private const array EDGE_FAMILIES = ['ipv4' => ['IPv4', 'IPAddress'], 'ipv6' => ['IPv6', 'GlobalIPv6Address']];
    /** Player failures that show playback stopped advancing, as opposed to a run that never measured. */
    private const array STALL_FAILURES = ['continuous-stall', 'post-ready-waiting-or-stalled'];
    /**
     * Monitored jobs that are metadata work while queued or running: the sync jobs, and the runs of
     * the album match queue, which write the albums' MusicBrainz IDs.
     */
    private const array METADATA_JOBS = [
        'SyncLibraryMessage',
        'SyncAlbumMessage',
        'SyncSongMessage',
        'DrainAlbumMatchesMessage',
        'SyncArtistsMessage',
        'SyncArtistMessage',
    ];
    /** @var array<string,int> */
    private array $observedRoles = [];
    /** @var list<string> */
    private array $unexpectedExits = [];
    /** @var list<array{epochSeconds:float,output:string}> */
    private array $webControlRetries = [];
    /** @var array<string,true> Roles the scenario restarts on purpose; their new PID is not an unexpected exit. */
    private array $restartingRoles = [];
    /** @param array<string,mixed> $configuration */
    public function __construct(private readonly Runtime $runtime, private readonly Client $docker, private readonly string $directory, private readonly array $configuration)
    {
        PrivateDirectory::prepare($directory);
    }

    /** @param list<string> $arguments
     * @param array<string,string> $environment
     */
    public static function main(array $arguments, string $source, array $environment): int
    {
        $usage = 'Use qualify-deployment.php prepare|start|scenario|stop|report --state ABSOLUTE_DIRECTORY [--config FILE] [--from SEED_STATE] [--scenario NAME --repeat NUMBER [--players 1|2]] [--cleanup].';
        $action = array_shift($arguments);
        $options = [];
        while ($arguments !== []) {
            $key = array_shift($arguments);
            if ($key === '--cleanup') {
                $options[$key] = true;
                continue;
            }
            $value = array_shift($arguments);
            if (!in_array($key, ['--config', '--state', '--scenario', '--repeat', '--players', '--from'], true) || !is_string($value) || $value === '' || isset($options[$key])) {
                throw new \InvalidArgumentException($usage);
            }
            $options[$key] = $value;
        }
        if (!in_array($action, ['prepare', 'start', 'scenario', 'stop', 'report'], true) || !is_string($options['--state'] ?? null) || !str_starts_with($options['--state'], '/')) {
            throw new \InvalidArgumentException($usage);
        }
        if ((isset($options['--cleanup']) && $action !== 'stop') || (isset($options['--repeat']) && ($action !== 'scenario' || preg_match('/^[123]$/D', $options['--repeat']) !== 1))) {
            throw new \InvalidArgumentException('Use --cleanup only for stop and --repeat 1, 2 or 3 only for a scenario.');
        }
        if (isset($options['--players']) && ($action !== 'scenario' || preg_match('/^[12]$/D', $options['--players']) !== 1)) {
            throw new \InvalidArgumentException('Use --players 1 or 2 only for a scenario.');
        }
        $directory = $options['--state'];
        PrivateDirectory::prepare($directory);
        $directory = realpath($directory) ?: throw new \RuntimeException('Cannot resolve qualification state directory.');
        $from = isset($options['--from']) ? self::sourceDirectory($options['--from'], $directory) : null;
        if ($from !== null && $action !== 'prepare') {
            throw new \InvalidArgumentException('--from applies only to prepare.');
        }
        $lockDirectories = $from === null ? [$directory] : [$directory, $from];
        sort($lockDirectories, SORT_STRING);
        $locks = [];
        foreach ($lockDirectories as $lockedDirectory) {
            $locks[] = FileLock::acquire($lockedDirectory . '/operation.lock');
        }
        $saved = is_file($directory . '/qualification.json') ? AtomicFile::readJson($directory . '/qualification.json') : null;
        $configuration = self::validateConfiguration(isset($options['--config']) ? JsonDocument::read($options['--config']) : ($saved['configuration'] ?? []));
        if ($saved !== null && ($saved['configuration'] ?? null) != $configuration) {
            throw new \RuntimeException('Saved qualification configuration differs; use a fresh state directory.');
        }
        $tooling = ToolingConfiguration::forRepository($source, $environment, ['budgets' => ['fixture' => $configuration['fixtureTimeoutSeconds']]]);
        $runtime = new Runtime($source, max($configuration['fixtureTimeoutSeconds'], $configuration['maintenanceDeadlineSeconds'] + 1800), $environment, $tooling);
        try {
            $target = $saved === null ? new TargetResolver($runtime->executor, $environment)->resolve($tooling->docker, $directory . '/transport') : Target::fromArray($saved['target']);
            $qualification = new self($runtime, new Client($runtime->executor, $target, $environment), $directory, $configuration);
            $result = match ($action) {
                'prepare' => $qualification->prepare($from),
                'start' => $qualification->start(),
                'scenario' => $qualification->scenario((string) ($options['--scenario'] ?? ''), (int) ($options['--repeat'] ?? 1), isset($options['--players']) ? (int) $options['--players'] : null),
                'stop' => $qualification->stop(($options['--cleanup'] ?? false) === true),
                'report' => $qualification->report(),
            };
            fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            return isset($result['failure']) ? 1 : 0;
        } finally {
            $runtime->close();
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    /** @param array<string,mixed> $value
     * @return array<string,mixed>
     */
    public static function validateConfiguration(array $value): array
    {
        JsonDocument::keys($value, ['version', 'name', 'deployment', 'replacementSize', 'datasetRun', 'fixtureTimeoutSeconds', 'durationSeconds', 'maintenanceDeadlineSeconds', 'observerMemoryMiB', 'nodeExecutable', 'chromiumExecutablePath', 'host'], 'qualification configuration');
        if (($value['version'] ?? null) !== 1 || !is_array($value['deployment'] ?? null) || !is_array($value['host'] ?? null)) {
            throw new \InvalidArgumentException('Qualification requires version, deployment and host evidence.');
        }
        $deployment = Configuration::fromArray($value['deployment']);
        if (($value['name'] ?? null) !== $deployment->name) {
            throw new \InvalidArgumentException('Qualification and deployment names must agree.');
        }
        if (!is_string($value['datasetRun'] ?? null)) {
            throw new \InvalidArgumentException('Record the deterministic dataset run identifier.');
        }
        Dataset::plan($value['datasetRun']);
        $value += ['fixtureTimeoutSeconds' => 7200, 'durationSeconds' => 1800, 'maintenanceDeadlineSeconds' => 7200, 'observerMemoryMiB' => 128, 'nodeExecutable' => '/usr/bin/node'];
        foreach (['fixtureTimeoutSeconds', 'durationSeconds', 'maintenanceDeadlineSeconds', 'observerMemoryMiB'] as $key) {
            if (!is_int($value[$key]) || $value[$key] < 1) {
                throw new \InvalidArgumentException('Qualification budgets require positive integers.');
            }
        }
        if ($value['durationSeconds'] < 1800 || $value['maintenanceDeadlineSeconds'] < max(3600, $value['durationSeconds']) || $value['fixtureTimeoutSeconds'] < 3600 || $value['observerMemoryMiB'] < 64) {
            throw new \InvalidArgumentException('Keep overlap >=1800 seconds and fixture/maintenance budgets >=3600 seconds.');
        }
        foreach (['nodeExecutable', 'chromiumExecutablePath'] as $key) {
            if (isset($value[$key]) && (!is_string($value[$key]) || !str_starts_with($value[$key], '/'))) {
                throw new \InvalidArgumentException('Browser tools require absolute executable paths.');
            }
        }
        if (!is_int($value['host']['constraintBytes'] ?? null) || $value['host']['constraintBytes'] < 1
            || !is_string($value['host']['storage'] ?? null) || $value['host']['storage'] === ''
            || !is_string($value['host']['description'] ?? null) || $value['host']['description'] === '') {
            throw new \InvalidArgumentException('Record whole-host memory constraint, storage and hardware description.');
        }
        $value['deployment'] = $deployment->toArray();
        if (array_key_exists('replacementSize', $value)) {
            $replacement = Configuration::fromArray(array_replace($value['deployment'], ['size' => $value['replacementSize']]));
            if ($replacement->size == $deployment->size) {
                throw new \InvalidArgumentException('The replacement size must differ from the deployment size.');
            }
            $value['replacementSize'] = $replacement->size;
        }
        return $value;
    }

    /** @return array<string,mixed> */
    public function prepare(?string $from = null): array
    {
        if (is_file($this->statePath())) {
            throw new \RuntimeException('Qualification state already exists; resume its saved stage or use a fresh directory.');
        }
        if ($from !== null) {
            return $this->prepareFrom($from);
        }
        $state = ['version' => 1, 'phase' => 'preparing', 'configuration' => $this->configuration,
            'target' => $this->docker->target->toArray(), 'runs' => [], 'freshCopyConsumed' => false];
        $this->save($state);
        $deployment = Configuration::fromArray($this->configuration['deployment']);
        $preset = $this->preset();
        $preset->render($deployment);
        $deploymentState = $this->deploymentState();
        $this->requireFrontendBuild($deploymentState);
        $volume = $deployment->volumes['media'];
        if ($this->docker->run(['volume', 'inspect', $volume], check: false)->exitCode === 0) {
            throw new \RuntimeException('Source volume already exists; use a fresh qualification deployment name.');
        }
        new ResourceLedger($this->directory . '/source-volume.json', $this->docker, $this->runtime->environment)->create(
            ResourceKind::Volume,
            $volume,
            ['--label', 'org.baander.preset.owner=' . $deploymentState['owner'], '--label', 'org.baander.preset=' . $deployment->name],
        );
        PrivateDirectory::prepare($this->directory . '/dataset');
        $manifest = Dataset::prepare(
            $this->docker,
            $this->runtime,
            $deploymentState['images']['application']['id'],
            $volume,
            $this->directory . '/dataset',
            $this->configuration['datasetRun'],
            max(1860, $this->configuration['durationSeconds'] + 60),
        );
        AtomicFile::writeJson($this->directory . '/dataset-manifest.json', $manifest);
        $layout = ApplicationLayout::fromArray($deploymentState['layout']);
        $images = new Images($this->docker, $this->directory . '/images', $layout)->build($deploymentState['images']['application']['id'], $deploymentState['images']['operator']['id'], $deploymentState['sourceRevision'], $this->directory . '/dataset-manifest.json');
        $effective = $deployment->toArray();
        foreach (['application' => 'app', 'worker' => 'worker', 'operator' => 'operator'] as $role => $image) {
            $effective['images'][$role] = $images[$image];
        }
        $preset->render(Configuration::fromArray($effective));
        AtomicFile::writeJson($this->directory . '/deployment-configuration.json', $effective);
        $state['effectiveDeployment'] = $effective;
        $state['images'] = $images;
        $state['hostObservation'] = $this->docker->validateIdentity();
        if (($state['hostObservation']['MemTotal'] ?? PHP_INT_MAX) > $this->configuration['host']['constraintBytes']) {
            throw new \RuntimeException('Docker host exceeds the declared whole-host memory constraint.');
        }
        $state['datasetDigest'] = self::datasetDigest($manifest);
        $state['phase'] = 'prepared';
        $state['preparation'] = ['outsideMeasurement' => true, 'filesystemCache' => 'Generation may leave a warm host page cache; cold means new catalog and first import, not cold filesystem cache.'];
        $this->save($state);
        return $this->publicState($state);
    }

    public static function sourceDirectory(string $from, string $destination): string
    {
        if (!str_starts_with($from, '/') || !str_starts_with($destination, '/')) {
            throw new \InvalidArgumentException('Fixture reuse requires absolute state directories.');
        }
        PrivateDirectory::assertNoSymlinks($from);
        PrivateDirectory::assertNoSymlinks($destination);
        $source = realpath($from);
        $target = realpath($destination);
        if ($source === false || $target === false || $source === $target || str_starts_with($source . '/', $target . '/') || str_starts_with($target . '/', $source . '/')) {
            throw new \InvalidArgumentException('Source and child state directories must exist and must not contain one another.');
        }
        return $source;
    }

    /** @param array<string,mixed> $seed
     * @param array<string,mixed> $configuration
     * @param array<string,mixed> $target
     */
    public static function validateSeed(array $seed, array $configuration, array $target): void
    {
        if (($seed['version'] ?? null) !== 1 || !in_array($seed['phase'] ?? null, ['prepared', 'running', 'stopped'], true)
            || isset($seed['borrowedFrom']) || isset($seed['pendingRename'])
            || isset($seed['changedSourcePath']) || isset($seed['activeRun'])
            || ($seed['target']['daemonId'] ?? null) !== ($target['daemonId'] ?? null) || ($seed['target']['endpoint'] ?? null) !== ($target['endpoint'] ?? null)) {
            throw new \RuntimeException('Fixture seed must be an idle original prepared/imported state on the same Docker target, without source renames.');
        }
        if (($seed['configuration']['name'] ?? null) === $configuration['name']) {
            throw new \RuntimeException('A child requires a distinct deployment name.');
        }
        foreach (['datasetRun', 'durationSeconds', 'maintenanceDeadlineSeconds', 'observerMemoryMiB'] as $key) {
            if (($seed['configuration'][$key] ?? null) !== $configuration[$key]) {
                throw new \RuntimeException('Fixture reuse must preserve workload timing and dataset: ' . $key);
            }
        }
        foreach (['images'] as $key) {
            if (($seed['configuration']['deployment'][$key] ?? null) != $configuration['deployment'][$key]) {
                throw new \RuntimeException('Fixture reuse must preserve non-profile deployment ' . $key . '.');
            }
        }
        foreach (array_keys($seed['runs'] ?? []) as $run) {
            if ($run !== 'cold-startup') {
                throw new \RuntimeException('A fixture seed cannot have attempted overlap scenarios.');
            }
        }
    }

    /** @param array<string,mixed> $state */
    public static function assertBorrowersCleaned(array $state, string $directory): void
    {
        foreach ($state['borrowers'] ?? [] as $path => $record) {
            $child = AtomicFile::readJson($path . '/qualification.json');
            if (($child['phase'] ?? null) !== 'cleaned' || ($child['borrowedFrom']['stateDirectory'] ?? null) !== $directory
                || ($child['borrowedFrom']['borrowerId'] ?? null) !== $record['borrowerId']) {
                throw new \RuntimeException('Retain shared fixture images until registered child cleanup completes: ' . $path);
            }
        }
    }

    /** @return array<string,mixed> */
    private function prepareFrom(string $from): array
    {
        $seed = AtomicFile::readJson($from . '/qualification.json');
        self::validateSeed($seed, $this->configuration, $this->docker->target->toArray());
        $seedDeployment = new StateStore($from . '/deployment')->load() ?? throw new \RuntimeException('Fixture seed deployment is missing.');
        $manifestText = file_get_contents($from . '/dataset-manifest.json');
        if ($manifestText === false || strlen($manifestText) > 16777216
            || hash('sha256', $manifestText) !== ($seed['images']['manifest']['files']['files/var/qualification/dataset.json'] ?? null)) {
            throw new \RuntimeException('Seed dataset manifest differs from the immutable image input.');
        }
        $manifest = json_decode($manifestText, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || self::datasetDigest($manifest) !== $seed['datasetDigest']) {
            throw new \RuntimeException('Seed dataset identity is invalid.');
        }
        $imageOwnership = AtomicFile::readJson($seed['images']['ownershipReceipt']);
        foreach (['app', 'worker', 'operator'] as $role) {
            $inspection = json_decode($this->docker->run(['image', 'inspect', $seed['images'][$role]])->stdout, true, flags: JSON_THROW_ON_ERROR)[0];
            if (($inspection['Id'] ?? null) !== $seed['images'][$role]
                || ($inspection['Config']['Labels'][Images::OVERLAY_LABEL] ?? null) !== $seed['images']['manifestDigest']
                || ($inspection['Config']['Labels']['org.baander.tooling.run'] ?? null) !== $imageOwnership['token']) {
                throw new \RuntimeException('Seed overlay image identity or ownership changed.');
            }
        }
        $effective = $this->configuration['deployment'];
        foreach (['application' => 'app', 'worker' => 'worker', 'operator' => 'operator'] as $role => $image) {
            $effective['images'][$role] = $seed['images'][$image];
        }
        foreach (['postgres', 'gateway', 'redis'] as $role) {
            $effective['images'][$role] = $seedDeployment['images'][$role]['id'];
        }
        if (array_intersect(array_values($effective['volumes']), array_values($seedDeployment['configuration']['volumes'])) !== []) {
            throw new \RuntimeException('Every child data volume must be separate from the seed.');
        }
        $borrowerId = random_bytes(16) |> bin2hex(...);
        $state = ['version' => 1, 'phase' => 'preparing', 'configuration' => $this->configuration, 'target' => $this->docker->target->toArray(),
            'runs' => [], 'freshCopyConsumed' => false, 'images' => $seed['images'], 'effectiveDeployment' => $effective,
            'datasetDigest' => $seed['datasetDigest'], 'borrowedFrom' => ['stateDirectory' => $from, 'borrowerId' => $borrowerId]];
        $this->save($state);
        $seed['borrowers'][$this->directory] = ['borrowerId' => $borrowerId];
        AtomicFile::writeJson($from . '/qualification.json', $seed);
        AtomicFile::write($this->directory . '/dataset-manifest.json', $manifestText);
        $this->preset()->render(Configuration::fromArray($effective));
        $childDeployment = $this->deploymentState();
        $sourceVolume = $seedDeployment['configuration']['volumes']['media'];
        $destinationVolume = $childDeployment['configuration']['volumes']['media'];
        if (!$this->ownedVolume($sourceVolume, $seedDeployment['owner']) || $sourceVolume === $destinationVolume
            || $this->docker->run(['volume', 'inspect', $destinationVolume], check: false)->exitCode === 0) {
            throw new \RuntimeException('Fixture copying requires an owned source and a fresh distinct destination volume.');
        }
        new ResourceLedger($this->directory . '/source-volume.json', $this->docker, $this->runtime->environment)->create(
            ResourceKind::Volume,
            $destinationVolume,
            ['--label', 'org.baander.preset.owner=' . $childDeployment['owner'], '--label', 'org.baander.preset=' . $this->configuration['name']],
        );
        $copy = DisposableContainer::run(
            $this->docker,
            $this->directory . '/fixture-copy-resources.json',
            [
                '--network', 'none', '--read-only', '--user', '0:0', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--memory', '256m', '--memory-swap', '256m', '--entrypoint', 'php',
                '--mount', 'type=volume,src=' . $sourceVolume . ',dst=/seed,readonly,volume-nocopy',
                '--mount', 'type=volume,src=' . $destinationVolume . ',dst=/destination,volume-nocopy',
                $seed['images']['app'], '-d', 'memory_limit=128M', '-r', self::copyProgram(), '/seed', '/destination',
            ],
            $this->runtime->environment,
            $this->runtime->configuration->budgets->seconds('cleanup'),
            input: json_encode(['files' => $manifest['files']], JSON_THROW_ON_ERROR),
            timeout: $this->configuration['fixtureTimeoutSeconds'],
        );
        $copyReceipt = json_decode($copy->stdout, true, flags: JSON_THROW_ON_ERROR);
        if (($copyReceipt['verifiedMedia'] ?? null) !== 2300) {
            throw new \RuntimeException('Fixture copy did not verify all 2300 media files.');
        }
        AtomicFile::writeJson($this->directory . '/fixture-copy.json', $copyReceipt);
        $state['phase'] = 'prepared';
        $state['hostObservation'] = $this->docker->validateIdentity();
        if (($state['hostObservation']['MemTotal'] ?? PHP_INT_MAX) > $this->configuration['host']['constraintBytes']) {
            throw new \RuntimeException('Docker host exceeds the declared memory constraint.');
        }
        $state['preparation'] = ['outsideMeasurement' => true, 'sameImagesAndDatasetAs' => $from, 'filesystemCache' => 'Copying may warm the host page cache; cold means a fresh catalog, not cold filesystem cache.'];
        AtomicFile::writeJson($this->directory . '/deployment-configuration.json', $effective);
        $this->save($state);
        return $this->publicState($state);
    }

    public static function copyProgram(): string
    {
        return <<<'CODE'
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
[$source, $destination] = [$argv[1], $argv[2]];
if (count(scandir($destination)) !== 2) { throw new RuntimeException('Fixture destination is not empty.'); }
$verify = static function(string $root) use ($input): int {
    $count = 0;
    foreach ($input['files'] as $file) {
        $relative = $file['path'];
        if (!is_string($relative) || str_starts_with($relative, '/') || in_array('..', explode('/', $relative), true)) { throw new RuntimeException('Invalid fixture media path.'); }
        $path = $root . '/' . $relative;
        if (is_link($path) || !is_file($path) || filesize($path) !== $file['size'] || hash_file('xxh3', $path) !== $file['hash']) { throw new RuntimeException('Fixture media identity changed.'); }
        ++$count;
    }
    return $count;
};
$before = $verify($source);
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
$copied = 0;
$bytes = 0;
foreach ($files as $file) {
    if (++$copied > 10000 || $file->isLink()) { throw new RuntimeException('Fixture source contains excessive entries or a link.'); }
    $target = $destination . substr($file->getPathname(), strlen($source));
    if ($file->isDir()) { if (!mkdir($target, 0755)) { throw new RuntimeException('Cannot create fixture directory.'); } }
    elseif ($file->isFile()) { if (!copy($file->getPathname(), $target) || !chmod($target, 0644) || hash_file('sha256',$target) !== hash_file('sha256',$file->getPathname())) { throw new RuntimeException('Fixture copy differs.'); } $bytes += $file->getSize(); }
    else { throw new RuntimeException('Fixture source contains a special file.'); }
}
$after = $verify($destination);
echo json_encode(['verifiedMedia'=>$after,'sourceVerifiedMedia'=>$before,'copiedEntries'=>$copied,'copiedBytes'=>$bytes], JSON_THROW_ON_ERROR);
CODE;
    }

    /** @return array<string,mixed> */
    public function start(): array
    {
        $state = $this->state();
        if (!in_array($state['phase'], ['prepared', 'stopped'], true)) {
            throw new \RuntimeException('Start requires prepared or stopped qualification state.');
        }
        $hostMemory = $this->requireHostMemory($state);
        if (isset($state['provision'])) {
            unset($state['shutdown'], $state['shutdownOperatorMeasurements']);
            $this->preset()->start(Configuration::fromArray($state['effectiveDeployment']));
            $state['phase'] = 'running';
            $this->save($state);
            return $this->publicState($state);
        }
        $directory = $this->directory . '/runs/cold-startup';
        PrivateDirectory::prepare($directory);
        $state['phase'] = 'starting';
        $state['activeRun'] = 'cold-startup';
        $this->save($state);
        $receipt = ['version' => 1, 'scenario' => 'cold-startup', 'failure' => null, 'hostMemory' => $hostMemory, 'cleanup' => []];
        $observer = null;
        $contract = null;
        try {
            $declaration = $this->contract($state, 'cold-startup', 0, 0);
            $observer = $this->observer($state, $directory);
            $observer->start($this->configuration['maintenanceDeadlineSeconds'] + 600);
            $marker = $observer->update([], 'measured');
            $receipt['started'] = $marker;
            $contract = RunContract::fromArray(array_replace($declaration->toArray(), ['startedMonotonic' => $marker['monotonic']]));
            AtomicFile::writeJson($directory . '/contract.json', $contract->toArray());
            $receipt['operatorBoundary'] = $this->operatorInventory();
            $receipt['helperBoundary'] = $this->operatorInventory(true);
            $receipt['operatorRequiredActions'] = ['prepare' => 1, 'ipc-initialize' => 1, 'create' => 1, 'start' => 1, 'readiness' => 1];
            $receipt['nativeBefore'] = $this->verifyImageWrappers($state, $directory);
            $this->preset()->start(Configuration::fromArray($state['effectiveDeployment']));
            $observer->update($this->roles(), 'measured');
            $receipt['proxyTrust'] = $this->proxyTrust($directory);
            if ($receipt['proxyTrust']['status'] !== 'passed') {
                throw new \RuntimeException('Proxy trust failed: ' . implode(' ', $receipt['proxyTrust']['failures']));
            }
            $users = [];
            for ($index = 0; $index < 6; ++$index) {
                $users[] = ['email' => $this->configuration['name'] . '-' . $index . '@baander.app', 'name' => 'Qualification ' . $index, 'password' => random_bytes(24) |> bin2hex(...)];
            }
            AtomicFile::writeJson($this->directory . '/users.json', $users);
            $application = new Application($this->docker, $this->deploymentState());
            $state['provision'] = $application->provision($this->dataset(), $users);
            $this->save($state);
            $receipt['scanDispatch'] = $application->startScan(array_column($state['provision']['libraries'], 'id'));
            $receipt['catalogIngestion'] = $this->waitMaintenance($state, $application, $observer, $directory, $marker, 0, null, false);
            $receipt['metadataDispatch'] = $application->startMetadataSync();
            $receipt['maintenance'] = $this->waitMaintenance($state, $application, $observer, $directory, $marker, self::COLD_MINIMUM_SECONDS);
            $receipt['jitStatements'] = $this->jitStatements();
            $receipt['nativeAfter'] = $this->verifyNativeWrappers($state);
            $state['playbackSlots'] = $application->playbackSlots($this->dataset());
            $state['phase'] = 'running';
        } catch (\Throwable $error) {
            $receipt['failure'] = $error->getMessage();
            try {
                $receipt['serviceStates'] = self::serviceStates($this->containers());
            } catch (\Throwable $inspection) {
                $receipt['serviceStates'] = null;
                $receipt['serviceStateFailure'] = $inspection->getMessage();
            }
            $state['phase'] = 'start-failed';
            throw $error;
        } finally {
            if ($observer !== null) {
                $receipt = $this->finishObservation($state, $observer, $directory, $receipt);
            }
            AtomicFile::writeJson($directory . '/receipt.json', $receipt);
            if ($contract !== null) {
                AtomicFile::writeJson($directory . '/evidence.json', $this->evidence($contract, $receipt));
            }
            $state['runs']['cold-startup'] = $directory;
            unset($state['activeRun']);
            $this->save($state);
        }
        return $this->publicState($state);
    }

    /** @return array<string,mixed> */
    public function scenario(string $scenario, int $repeat = 1, ?int $players = null): array
    {
        if ($scenario === 'deployment-replacement') {
            if ($players !== null) {
                throw new \InvalidArgumentException('A deployment replacement runs no players.');
            }
            return $this->replaceDeployment($repeat);
        }
        $players ??= 2;
        if (!in_array($scenario, RunContract::PLAYER_SCENARIOS, true) || $repeat < 1 || $repeat > 3 || !in_array($players, [1, 2], true)) {
            throw new \InvalidArgumentException('Select original-overlap, fresh-copy-overlap, mixed-overlap, recovery, insufficient-memory or deployment-replacement, repeat 1, 2 or 3, and 1 or 2 players.');
        }
        $state = $this->state();
        if ($state['phase'] !== 'running' || !isset($state['provision'], $state['playbackSlots'])) {
            throw new \RuntimeException('Start and complete first import before a playback scenario.');
        }
        if (($state['borrowers'] ?? []) !== []) {
            throw new \RuntimeException('A shared fixture seed cannot run source-mutating scenarios. Use a prepared child.');
        }
        $key = $scenario . '-' . $repeat;
        if (isset($state['runs'][$key]) || ($scenario === 'fresh-copy-overlap' && $state['freshCopyConsumed'])) {
            throw new \RuntimeException('Use a fresh qualification/deployment state for this repeat; fresh copy sources cannot be reused.');
        }
        $hostMemory = $this->requireHostMemory($state);
        $directory = $this->directory . '/runs/' . $key;
        PrivateDirectory::prepare($directory);
        $state['activeRun'] = $key;
        $state['phase'] = 'scenario-running';
        if ($scenario === 'fresh-copy-overlap') {
            $state['freshCopyConsumed'] = true;
        }
        $this->save($state);
        $observer = null;
        $maintenance = null;
        $browser = null;
        $browserConfiguration = null;
        $contract = null;
        $playerLabel = $players === 1 ? 'The real player' : 'Both real players';
        $receipt = ['version' => 1, 'scenario' => $scenario, 'repeat' => $repeat, 'players' => $players, 'failure' => null, 'hostMemory' => $hostMemory, 'cleanup' => []];
        try {
            if ($scenario === 'fresh-copy-overlap' && $this->existingCopyJobs($state) !== []) {
                throw new \RuntimeException('Fresh-copy sources already have jobs; use a fresh deployment.');
            }
            $observer = $this->observer($state, $directory);
            $observer->start($this->configuration['maintenanceDeadlineSeconds'] + 600);
            $marker = $observer->update($this->roles(), 'measured');
            $contract = $this->contract($state, $scenario, $marker['monotonic'], $players);
            AtomicFile::writeJson($directory . '/contract.json', $contract->toArray());
            $receipt['started'] = $marker;
            $receipt['operatorBoundary'] = $this->operatorInventory();
            $receipt['helperBoundary'] = $this->operatorInventory(true);
            $receipt['operatorRequiredActions'] = ['readiness' => 2];
            $this->operatorCheckpoint();
            $receipt['nativeBefore'] = $this->verifyNativeWrappers($state);
            $receipt['fileChange'] = $this->renameSource($state, $scenario, $repeat, $directory);
            $receipt['changedFileDiscoveryExercised'] = false;
            $maintenance = $this->startMaintenance($state, $directory);
            $receipt['maintenanceStartedBeforeBrowser'] = true;
            $browserConfiguration = $this->browserConfiguration($state, $scenario, $directory, $players);
            AtomicFile::writeJson($directory . '/browser.json', $browserConfiguration);
            $browser = $this->runtime->start(
                [$this->configuration['nodeExecutable'], $this->runtime->root . '/ui/web/tests/e2e/qualification/driver.mjs', $directory . '/browser.json'],
                timeout: $this->configuration['maintenanceDeadlineSeconds'] + 300,
                logPath: $directory . '/browser.stdout',
                stderrLogPath: $directory . '/browser.stderr',
            );

            $this->runtime->await(function () use ($browser, $browserConfiguration, $playerLabel): bool {
                if (!$this->runtime->alive($browser)) {
                    throw new \RuntimeException('Browser exited before ' . lcfirst($playerLabel) . ' became ready.');
                }
                return is_file($browserConfiguration['readyPath']);
            }, 300, .1, $playerLabel . ' did not become ready.');
            $receipt['browserReady'] = AtomicFile::readJson($browserConfiguration['readyPath']);
            $application = new Application($this->docker, $this->deploymentState(), $state['provision']['libraries']);
            $readyMarker = $observer->update($this->roles(), 'measured');
            if ($scenario === 'recovery') {
                $receipt['recovery'] = $this->interruptPostgres($observer, $maintenance);
            }
            $receipt['maintenance'] = $this->waitMaintenance(
                $state,
                $application,
                $observer,
                $directory,
                $marker,
                $readyMarker['monotonic'] - $marker['monotonic'] + $this->configuration['durationSeconds'] + 3,
                $maintenance,
            );
            $receipt['jitStatements'] = $this->jitStatements();
            $receipt['changedFileDiscoveryExercised'] = $this->verifyRenamedSource($receipt['fileChange']);
            $receipt['maintenanceCommandExit'] = $this->runtime->wait($maintenance, false)->exitCode;
            if ($receipt['maintenanceCommandExit'] === 0) {
                $receipt['maintenanceCommandResults'] = self::parseMaintenanceLog($directory . '/maintenance.stdout');
                self::metadataSyncJob($receipt['maintenanceCommandResults'], count($state['provision']['libraries']));
            }
            if ($receipt['maintenanceCommandExit'] !== 0) {
                throw new \RuntimeException('Normal maintenance commands did not exit successfully.');
            }
            $until = Runtime::now() + max(0, $this->configuration['durationSeconds'] - $receipt['maintenance']['scan']['completedAtSeconds']) + 3;
            while (Runtime::now() < $until) {
                $observer->update($this->roles(), 'measured');
                $this->runtime->pause(1);
            }
            $browserResult = $this->runtime->wait($browser, false);
            $receipt['browserExitCode'] = $browserResult->exitCode;
            $receipt['browser'] = AtomicFile::readJson($browserConfiguration['outputPath'] . '.summary.json');
            $receipt['nativeAfter'] = $this->verifyNativeWrappers($state);
            $this->operatorCheckpoint();
            $receipt['freshCopyPlans'] = $scenario === 'fresh-copy-overlap' ? $this->freshCopyPlans($receipt['browser'], $marker['epochSeconds'], $players) : [];
        } catch (\Throwable $error) {
            $receipt['failure'] = $error->getMessage();
            $state['phase'] = 'scenario-failed';
            if ($maintenance !== null && $this->runtime->alive($maintenance)) {
                $receipt['maintenanceCommandExit'] = $this->runtime->stop($maintenance)->exitCode;
            }
            if ($browser !== null && $browserConfiguration !== null && $this->runtime->alive($browser)) {
                AtomicFile::write($browserConfiguration['stopPath'], "stop\n");
                $this->runtime->wait($browser, false);
            }
            // Playback recorded before the failure stays evidence, notably for a run below the claimed size.
            if ($browserConfiguration !== null && !isset($receipt['browser']) && is_file($browserConfiguration['outputPath'] . '.summary.json')) {
                $receipt['browser'] = AtomicFile::readJson($browserConfiguration['outputPath'] . '.summary.json');
            }
        } finally {
            if ($observer !== null) {
                $receipt = $this->finishObservation($state, $observer, $directory, $receipt);
            }
            if ($scenario === 'fresh-copy-overlap' && $receipt['failure'] === null) {
                $receipt['copyMaintenanceOverlap'] = self::copyOverlapProof($directory, (float) ($receipt['maintenance']['metadata']['completedAtEpochSeconds'] ?? 0), $players);
            }
            AtomicFile::writeJson($directory . '/receipt.json', $receipt);
            $state['runs'][$key] = $directory;
            if ($receipt['failure'] === null) {
                $state['phase'] = 'running';
            }
            unset($state['activeRun']);
            $this->save($state);
            if ($contract !== null) {
                AtomicFile::writeJson($directory . '/evidence.json', $this->evidence($contract, $receipt));
            }
        }
        return ['scenario' => $key, 'directory' => $directory, 'failure' => $receipt['failure'], 'qualificationClaim' => false];
    }

    /**
     * Stops PostgreSQL while the players stream and background work is queued, starts it again, and waits
     * until the worker pair and the web workers answer again.
     *
     * @return array<string,mixed>
     */
    private function interruptPostgres(Observer $observer, RunningProcess $maintenance): array
    {
        // The maintenance commands only dispatch; their work must be queued before the outage, not refused by it.
        while ($this->runtime->alive($maintenance)) {
            $observer->update($this->roles(), 'measured');
            $this->runtime->pause(1);
        }
        if (($maintenance->result()->exitCode ?? 1) !== 0) {
            throw new \RuntimeException('Normal maintenance commands failed before PostgreSQL stopped.');
        }
        $deployment = $this->deploymentState();
        $name = $deployment['configuration']['name'];
        $file = $deployment['composeFile'];
        $this->restartingRoles['postgres'] = true;
        $stopped = $observer->update($this->roles(), 'measured');
        $this->docker->compose($name, $file, ['stop', '--timeout', '30', 'postgres'], timeout: 60);
        $until = Runtime::now() + self::POSTGRES_OUTAGE_SECONDS;
        while (Runtime::now() < $until) {
            $observer->update($this->roles(), 'measured');
            $this->runtime->pause(1);
        }
        $this->docker->compose($name, $file, ['up', '--detach', '--wait', '--no-recreate', '--no-deps', 'postgres'], timeout: 180);
        $started = $observer->update($this->roles(), 'measured');
        unset($this->restartingRoles['postgres']);
        $deadline = Runtime::now() + self::RECOVERY_DEADLINE_SECONDS;
        $unrecovered = [];
        while (true) {
            $observer->update($this->roles(), 'measured');
            try {
                $this->operatorCheckpoint();
                $this->diagnostics();
                break;
            } catch (\Throwable $error) {
                $unrecovered[$error->getMessage()] = true;
                if (Runtime::now() >= $deadline) {
                    throw new \RuntimeException('The deployment did not recover within ' . self::RECOVERY_DEADLINE_SECONDS . ' seconds after PostgreSQL restarted: ' . $error->getMessage());
                }
                $this->runtime->pause(10);
            }
        }
        $recovered = $observer->update($this->roles(), 'measured');
        return ['recovered' => true, 'postgresStopped' => $stopped, 'postgresStarted' => $started, 'recoveredAt' => $recovered,
            'outageSeconds' => $started['monotonic'] - $stopped['monotonic'], 'recoverySeconds' => $recovered['monotonic'] - $started['monotonic'],
            'checksBeforeRecovery' => array_slice(array_keys($unrecovered), 0, 20)];
    }

    /**
     * Replaces the running deployment with a boot of another size and confirms that the new boot serves the
     * imported catalog. Successive repeats alternate between the configured size and the replacement size.
     *
     * @return array<string,mixed>
     */
    private function replaceDeployment(int $repeat): array
    {
        if ($repeat < 1 || $repeat > 3) {
            throw new \InvalidArgumentException('Select repeat 1, 2 or 3.');
        }
        if (!isset($this->configuration['replacementSize'])) {
            throw new \RuntimeException('Declare replacementSize in the qualification configuration before replacing the deployment.');
        }
        $state = $this->state();
        if ($state['phase'] !== 'running' || !isset($state['provision'])) {
            throw new \RuntimeException('Start and complete first import before replacing the deployment.');
        }
        $key = 'deployment-replacement-' . $repeat;
        if (isset($state['runs'][$key])) {
            throw new \RuntimeException('Use a fresh qualification/deployment state for this repeat.');
        }
        $hostMemory = $this->requireHostMemory($state);
        $directory = $this->directory . '/runs/' . $key;
        PrivateDirectory::prepare($directory);
        $current = $state['effectiveDeployment'];
        $size = $current['size'] == $this->configuration['replacementSize'] ? $this->configuration['deployment']['size'] : $this->configuration['replacementSize'];
        $replacement = array_replace($current, ['size' => $size]);
        $state['activeRun'] = $key;
        $state['phase'] = 'scenario-running';
        $this->save($state);
        $receipt = ['version' => 1, 'scenario' => 'deployment-replacement', 'repeat' => $repeat, 'failure' => null, 'hostMemory' => $hostMemory,
            'before' => $this->bootIdentity()];
        try {
            $this->preset()->start(Configuration::fromArray($replacement));
            $state['effectiveDeployment'] = $replacement;
            AtomicFile::writeJson($this->directory . '/deployment-configuration.json', $replacement);
            $receipt['after'] = $this->bootIdentity();
            $receipt['serving'] = $this->serving($state, $directory);
        } catch (\Throwable $error) {
            $receipt['failure'] = $error->getMessage();
        } finally {
            $receipt['check'] = self::replacementCheck($receipt);
            AtomicFile::writeJson($directory . '/receipt.json', $receipt);
            $state['runs'][$key] = $directory;
            $state['phase'] = $receipt['failure'] === null ? 'running' : 'scenario-failed';
            unset($state['activeRun']);
            $this->save($state);
        }
        return ['scenario' => $key, 'directory' => $directory, 'failure' => $receipt['check']['failures'][0] ?? null, 'qualificationClaim' => false];
    }

    /** @return array{profileFingerprint:mixed,composeHash:mixed,size:mixed,workerBootId:mixed} */
    private function bootIdentity(): array
    {
        $deployment = $this->deploymentState();
        $workers = new StateStore($this->directory . '/deployment')->workers()->load();
        return ['profileFingerprint' => $deployment['profileFingerprint'] ?? null, 'composeHash' => $deployment['composeHash'] ?? null,
            'size' => $deployment['configuration']['size'] ?? null, 'workerBootId' => $workers['boot_id'] ?? null];
    }

    /**
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function serving(array $state, string $directory): array
    {
        $this->operatorCheckpoint();
        $diagnostics = $this->diagnostics();
        $snapshot = $this->database(new DatabaseSampler(array_map(static fn(array $library): string => $library['id'], $state['provision']['libraries']), gmdate('Y-m-d\TH:i:s') . 'Z'));
        $health = $this->health();
        return ['workersReady' => true, 'webWorkers' => $diagnostics['web'], 'health' => $health, 'healthy' => self::healthy($health),
            'catalogIntact' => self::catalogIntact($snapshot), 'proxyTrust' => $this->proxyTrust($directory)];
    }

    /**
     * Observes how web sees clients through the gateway. Web asks the gateway for its health route, asks
     * its own edge address in each family of the edge network for the same route, and sends the
     * gateway's pinned address in each family one request that forges X-Forwarded-For; for a loopback
     * listener, a host-network container sends one to the published port. Web's access log then shows
     * the client address each probe was charged to.
     *
     * @return array<string,mixed>
     */
    private function proxyTrust(string $directory): array
    {
        $deployment = $this->deploymentState();
        $configuration = Configuration::fromArray($deployment['configuration']);
        $services = [];
        foreach ($this->containers() as $container) {
            $service = $container['Config']['Labels']['com.docker.compose.service'] ?? null;
            if (in_array($service, ['web', 'gateway'], true)) {
                $services[$service] = $container;
            }
        }
        $healthStatus = $this->webProgram(self::requestProgram(), ['http://gateway/health'])['httpStatus'] ?? null;
        $webAddresses = self::edgeAddresses($services['web'] ?? [], EdgeNetwork::name($configuration->name));
        $token = random_bytes(8) |> bin2hex(...);
        $webAnswers = [];
        $forwardedClients = [];
        foreach (self::edgeSubnets($configuration) as $family => $subnet) {
            $address = $webAddresses[$family];
            $answer = $address === null ? null : $this->webProgram(self::requestProgram(), ['http://' . self::urlHost($address) . ':' . self::WEB_PORT . '/health'])['httpStatus'] ?? null;
            $webAnswers[$family] = is_int($answer) ? $answer : null;
            // The gateway's literal address decides the family the request travels in.
            $path = 'qualification-forwarding-' . $family . '-' . $token;
            $this->webProgram(self::requestProgram(), ['http://' . self::urlHost($subnet->gatewayAddress) . '/' . $path, self::FORGED_CLIENT]);
            $client = $this->webProgram(self::accessLogProgram(), [$path])['client'] ?? null;
            $forwardedClients[$family] = is_string($client) ? $client : null;
        }
        $hairpinClient = null;
        if ($configuration->listensOnLoopback()) {
            DisposableContainer::run($this->docker, $directory . '/hairpin-probe-resources.json', [
                '--network', 'host', '--read-only', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--entrypoint', 'php',
                $deployment['images']['application']['id'], '-d', 'memory_limit=32M', '-r', self::requestProgram(),
                'http://' . self::urlHost($configuration->listenAddress) . ':' . $configuration->listenPort . '/qualification-hairpin-' . $token,
            ], $this->runtime->environment, $this->runtime->configuration->budgets->seconds('cleanup'), timeout: 30);
            $hairpinClient = $this->webProgram(self::accessLogProgram(), ['qualification-hairpin-' . $token])['client'] ?? null;
        }

        return self::proxyTrustCheck(
            $configuration,
            $services['web'] ?? [],
            $services['gateway'] ?? [],
            is_int($healthStatus) ? $healthStatus : null,
            $webAnswers,
            $forwardedClients,
            is_string($hairpinClient) ? $hairpinClient : null,
        );
    }

    /**
     * Web must trust exactly the gateway's pinned edge addresses, one per family of the edge network, and
     * the gateway must hold each and join the edge network alone. Web must reach the gateway's health
     * route and answer on its own edge address in each family. A request from web that forges
     * X-Forwarded-For must reach web under web's own edge address in the family it travelled in. For a
     * loopback listener, a host-local client must arrive from the edge bridge address of the listener's
     * family, or from the IPv4 bridge on an IPv4-only edge network, which the gateway trusts for the host.
     *
     * @param array<string,mixed> $web Docker's inspection of the web container.
     * @param array<string,mixed> $gateway Docker's inspection of the gateway container.
     * @param ?int $healthStatus The HTTP status web got from the gateway's health route.
     * @param array<string,?int> $webAnswers The HTTP status web got from its own edge address, keyed `ipv4` and `ipv6` by family.
     * @param array<string,?string> $forwardedClients The client address web logged for the forged request, keyed `ipv4` and `ipv6` by the family it travelled in.
     * @param ?string $hairpinClient The client address web logged for the host-local request.
     * @return array{status:string,failures:list<string>,trustedProxies:?string,gatewayNetworks:list<string>,gatewayAddresses:array<string,?string>,webAnswers:array<string,?int>,forwardedClients:array<string,?string>,expectedForwardedClients:array<string,?string>,hairpinClient:?string,expectedHairpinClient:?string,healthStatus:?int}
     */
    public static function proxyTrustCheck(Configuration $deployment, array $web, array $gateway, ?int $healthStatus, array $webAnswers, array $forwardedClients, ?string $hairpinClient): array
    {
        $edge = EdgeNetwork::name($deployment->name);
        $prefix = 'TRUSTED_PROXIES=';
        $trusted = array_find($web['Config']['Env'] ?? [], static fn(mixed $variable): bool => is_string($variable) && str_starts_with($variable, $prefix))
            |> (static fn(?string $variable): ?string => $variable === null ? null : substr($variable, strlen($prefix)));
        $expectedTrust = implode(',', $deployment->edge->gatewayAddresses());
        $gatewayNetworks = array_keys($gateway['NetworkSettings']['Networks'] ?? []);
        $gatewayAddresses = self::edgeAddresses($gateway, $edge);
        $webAddresses = self::edgeAddresses($web, $edge);
        // Docker's userland proxy forwards an IPv6 published port to an IPv4-only gateway from the IPv4 bridge.
        $listenSubnet = (str_contains($deployment->listenAddress, ':') ? $deployment->edge->ipv6 : null) ?? $deployment->edge->ipv4;
        $hairpinExpected = $deployment->listensOnLoopback() ? $listenSubnet->bridgeAddress : null;

        $failures = [];
        if ($gatewayNetworks !== [$edge]) {
            $failures[] = 'The gateway joins ' . implode(', ', $gatewayNetworks) . ' instead of the edge network alone.';
        }
        foreach (self::edgeSubnets($deployment) as $family => $subnet) {
            if (!self::sameAddress($gatewayAddresses[$family], $subnet->gatewayAddress)) {
                $failures[] = 'The gateway does not hold its pinned edge address ' . $subnet->gatewayAddress . '.';
            }
        }
        if ($trusted !== $expectedTrust) {
            $failures[] = 'Web trusts "' . $trusted . '" instead of exactly the gateway addresses ' . $expectedTrust . '.';
        }
        if ($healthStatus === null) {
            $failures[] = 'Web cannot reach the gateway health route.';
        }
        foreach (array_keys(self::edgeSubnets($deployment)) as $family) {
            $label = self::EDGE_FAMILIES[$family][0];
            if (!is_int($webAnswers[$family] ?? null)) {
                $failures[] = 'Web does not answer on its ' . $label . ' edge address "' . $webAddresses[$family] . '".';
            }
            $client = $forwardedClients[$family] ?? null;
            if ($webAddresses[$family] === null || !self::sameAddress($client, $webAddresses[$family])) {
                $failures[] = 'A request over ' . $label . ' that forged X-Forwarded-For reached web as "' . $client . '" instead of its sender\'s address.';
            }
        }
        if ($hairpinExpected !== null && !self::sameAddress($hairpinClient, $hairpinExpected)) {
            $failures[] = 'A host-local client reached web as "' . $hairpinClient . '" instead of the trusted edge bridge address ' . $hairpinExpected . '.';
        }

        return [
            'status' => $failures === [] ? 'passed' : 'failed',
            'failures' => $failures,
            'trustedProxies' => $trusted,
            'gatewayNetworks' => $gatewayNetworks,
            'gatewayAddresses' => $gatewayAddresses,
            'webAnswers' => $webAnswers,
            'forwardedClients' => $forwardedClients,
            'expectedForwardedClients' => $webAddresses,
            'hairpinClient' => $hairpinClient,
            'expectedHairpinClient' => $hairpinExpected,
            'healthStatus' => $healthStatus,
        ];
    }

    /** @return array<'ipv4'|'ipv6',EdgeSubnet> The deployment's edge subnet in each family its edge network carries. */
    private static function edgeSubnets(Configuration $deployment): array
    {
        return array_filter(['ipv4' => $deployment->edge->ipv4, 'ipv6' => $deployment->edge->ipv6]);
    }

    /** An address as a URL's host: an IPv6 literal in brackets. */
    private static function urlHost(string $address): string
    {
        return str_contains($address, ':') ? '[' . $address . ']' : $address;
    }

    /**
     * @param array<string,mixed> $container Docker's inspection of a container.
     * @return array<string,?string> The container's address on the network in each family, keyed `ipv4` and `ipv6`.
     */
    private static function edgeAddresses(array $container, string $network): array
    {
        $inspected = $container['NetworkSettings']['Networks'][$network] ?? [];

        return array_map(static function (array $family) use ($inspected): ?string {
            $address = $inspected[$family[1]] ?? null;

            return is_string($address) && $address !== '' ? $address : null;
        }, self::EDGE_FAMILIES);
    }

    /** Whether a logged or inspected address is the expected one, whatever its spelling. */
    private static function sameAddress(?string $address, string $expected): bool
    {
        return $address !== null && filter_var($address, FILTER_VALIDATE_IP) !== false && inet_pton($address) === inet_pton($expected);
    }

    /**
     * Sends one GET that closes its connection, with an optional forged client: argv[1] the URL, argv[2] the
     * forged X-Forwarded-For. The empty CURLOPT_PROXY keeps libcurl off any proxy named in the environment,
     * so the answer describes the direct path.
     */
    public static function requestProgram(): string
    {
        return <<<'PHP'
$headers = ['Connection: close'];
if (($argv[2] ?? '') !== '') {
    $headers[] = 'X-Forwarded-For: ' . $argv[2];
}
$curl = curl_init($argv[1]);
curl_setopt_array($curl, [CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 10, CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '']);
$status = curl_exec($curl) === false ? null : curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
echo json_encode(['httpStatus' => $status], JSON_THROW_ON_ERROR);
PHP;
    }

    /**
     * Lists what keeps the SPA shell from loading the web frontend, for the public directory argv[1]. The shell
     * takes its script and style tags from .vite/entrypoints.json, and the Symfony Vite bundle renders none when
     * that file is absent, so an image built from a checkout without a frontend build answers every page with
     * an empty root element.
     */
    public static function frontendBuildProgram(): string
    {
        return <<<'PHP'
$public = rtrim($argv[1], '/');
$failures = [];
$entrypoints = json_decode((string) @file_get_contents($public . '/.vite/entrypoints.json'), true);
if (!is_array($entrypoints) || !is_array($entrypoints['entryPoints'] ?? null)) {
    $failures[] = '.vite/entrypoints.json is missing or invalid';
} else {
    if (($entrypoints['viteServer'] ?? null) !== null) {
        $failures[] = '.vite/entrypoints.json names a Vite development server';
    }
    if (($entrypoints['entryPoints']['app']['js'] ?? []) === []) {
        $failures[] = 'the app entry point lists no script';
    }
    foreach ($entrypoints['entryPoints'] as $entry) {
        foreach (['js', 'css', 'preload', 'dynamic'] as $kind) {
            foreach ($entry[$kind] ?? [] as $file) {
                if (!is_string($file) || (int) @filesize($public . '/' . ltrim($file, '/')) === 0) {
                    $failures[] = (is_string($file) ? $file : 'an entry') . ' is missing or empty';
                }
            }
        }
    }
}
echo json_encode(['failures' => $failures], JSON_THROW_ON_ERROR);
PHP;
    }

    /**
     * Prints the client address of web's access log line for one probe path, waiting up to ten seconds
     * for the line: argv[1] the probe path's token, which no other request carries.
     */
    public static function accessLogProgram(): string
    {
        return <<<'PHP'
$log = rtrim((string) getenv('BAANDER_LOG_DIR'), '/') . '/prod.log';
$pattern = '~^(\S+) .*"GET /' . preg_quote($argv[1], '~') . ' ~';
$client = null;
$deadline = microtime(true) + 10;
while (true) {
    clearstatcache(true, $log);
    $handle = @fopen($log, 'rb');
    if ($handle !== false) {
        fseek($handle, max(0, (int) @filesize($log) - 4194304));
        while ($client === null && ($line = fgets($handle)) !== false) {
            $message = str_contains($line, $argv[1]) ? (json_decode($line, true)['message'] ?? null) : null;
            if (is_string($message) && preg_match($pattern, $message, $match) === 1) {
                $client = $match[1];
            }
        }
        fclose($handle);
    }
    if ($client !== null || microtime(true) >= $deadline) {
        break;
    }
    usleep(250000);
}
echo json_encode(['client' => $client], JSON_THROW_ON_ERROR);
PHP;
    }

    /**
     * @param list<string> $arguments
     * @return array<string,mixed>
     */
    private function webProgram(string $program, array $arguments): array
    {
        $deployment = $this->deploymentState();
        $output = $this->docker->compose($deployment['configuration']['name'], $deployment['composeFile'], ['exec', '-T', ...HostSampler::harnessLabel('probe'), 'web', 'php', '-r', $program, ...$arguments], timeout: 30)->stdout;
        $result = json_decode(trim($output), true, flags: JSON_THROW_ON_ERROR);

        return is_array($result) ? $result : [];
    }

    /**
     * Asks the new boot's gateway for the application health report until it answers healthy or the deadline passes.
     *
     * @return array{httpStatus:?int,body:mixed}
     */
    private function health(): array
    {
        $deployment = $this->deploymentState();
        $program = '$curl = curl_init("http://gateway/health");'
            . ' curl_setopt_array($curl, [CURLOPT_TIMEOUT => 10, CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => ""]);'
            . ' $body = curl_exec($curl);'
            . ' $status = $body === false ? null : curl_getinfo($curl, CURLINFO_RESPONSE_CODE);'
            . ' echo json_encode(["httpStatus" => $status, "body" => is_string($body) ? json_decode($body, true) : null], JSON_THROW_ON_ERROR);';
        $deadline = Runtime::now() + self::HEALTH_DEADLINE_SECONDS;
        do {
            $result = $this->docker->compose($deployment['configuration']['name'], $deployment['composeFile'], ['exec', '-T', ...HostSampler::harnessLabel('probe'), 'web', 'php', '-r', $program], timeout: 30, check: false);
            $health = $result->exitCode === 0 ? json_decode(trim($result->stdout), true) : null;
            $health = is_array($health) ? ['httpStatus' => is_int($health['httpStatus'] ?? null) ? $health['httpStatus'] : null, 'body' => $health['body'] ?? null] : ['httpStatus' => null, 'body' => null];
            if (self::healthy($health) || Runtime::now() >= $deadline) {
                return $health;
            }
            $this->runtime->pause(5);
        } while (true);
    }

    /** @param array{httpStatus:?int,body:mixed} $health */
    public static function healthy(array $health): bool
    {
        $body = $health['body'];
        return $health['httpStatus'] === 200 && is_array($body) && ($body['status'] ?? null) === 'healthy' && is_array($body['checks'] ?? null)
            && !array_any($body['checks'], static fn(mixed $check): bool => !is_array($check) || ($check['status'] ?? null) === 'unhealthy');
    }

    /** @param array<string,mixed> $snapshot */
    public static function catalogIntact(array $snapshot): bool
    {
        foreach (['music' => 2000, 'movies' => 50, 'episodes' => 250] as $role => $count) {
            $library = $snapshot['libraries'][$role] ?? [];
            if (($library['exists'] ?? false) !== true || ($library['indexedAvailableFiles'] ?? null) !== $count || ($library[$role === 'music' ? 'songs' : 'videos'] ?? null) !== $count) {
                return false;
            }
        }
        return true;
    }

    /**
     * A replacement passes only when a different boot, built from the changed size, serves the retained catalog.
     *
     * @param array<string,mixed> $receipt
     * @return array{version:int,scenario:string,status:string,failures:list<string>}
     */
    public static function replacementCheck(array $receipt): array
    {
        $failures = [];
        if (is_string($receipt['failure'] ?? null)) {
            $failures[] = $receipt['failure'];
        }
        $before = is_array($receipt['before'] ?? null) ? $receipt['before'] : [];
        $after = $receipt['after'] ?? null;
        if (!is_array($after)) {
            $failures[] = 'The replacement boot was not recorded.';
        } else {
            if (!is_string($after['profileFingerprint'] ?? null) || $after['profileFingerprint'] === ($before['profileFingerprint'] ?? null)) {
                $failures[] = 'The new boot has the same deployment fingerprint as the old one.';
            }
            if (!is_array($after['size'] ?? null) || $after['size'] == ($before['size'] ?? null)) {
                $failures[] = 'The new boot kept the old size.';
            }
            if (!is_string($after['workerBootId'] ?? null) || $after['workerBootId'] === ($before['workerBootId'] ?? null)) {
                $failures[] = 'The worker pair was not replaced.';
            }
        }
        $serving = is_array($receipt['serving'] ?? null) ? $receipt['serving'] : [];
        if (($serving['workersReady'] ?? null) !== true) {
            $failures[] = 'The new worker pair did not report ready.';
        }
        if (($serving['healthy'] ?? null) !== true) {
            $failures[] = 'The new boot did not answer its health check as healthy.';
        }
        if (($serving['catalogIntact'] ?? null) !== true) {
            $failures[] = 'The new boot does not serve the imported catalog.';
        }
        if (($serving['proxyTrust']['status'] ?? null) !== 'passed') {
            $failures[] = 'The new boot does not see clients through exactly its gateway.';
        }
        $failures = array_unique($failures) |> array_values(...);
        return ['version' => 1, 'scenario' => 'deployment-replacement', 'status' => $failures === [] ? 'passed' : 'failed', 'failures' => $failures];
    }

    /**
     * Refuses a host larger than the declared constraint or with swap; both would hide whether the deployment fits.
     *
     * @param array<string,mixed> $memory
     */
    public static function assertHostMemory(array $memory, int $constraintBytes): void
    {
        if (!is_int($memory['memTotalBytes'] ?? null) || $memory['memTotalBytes'] > $constraintBytes) {
            throw new \RuntimeException('Docker host exceeds the declared whole-host memory constraint.');
        }
        if (($memory['swapTotalBytes'] ?? null) !== 0) {
            throw new \RuntimeException('Docker host has swap; turn swap off before qualification.');
        }
    }

    /**
     * Refuses an application image whose SPA shell would load no web frontend, before preparation spends the
     * dataset generation and a cold start on a deployment the browser driver cannot log in to.
     *
     * @param array<string,mixed> $deploymentState
     */
    private function requireFrontendBuild(array $deploymentState): void
    {
        $public = ApplicationLayout::fromArray($deploymentState['layout'])->path('public');
        $output = DisposableContainer::run($this->docker, $this->directory . '/frontend-build-resources.json', [
            '--network', 'none', '--read-only', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', ...HostSampler::harnessLabel('probe'), '--entrypoint', 'php',
            $deploymentState['images']['application']['id'], '-d', 'memory_limit=32M', '-r', self::frontendBuildProgram(), $public,
        ], $this->runtime->environment, $this->runtime->configuration->budgets->seconds('cleanup'), timeout: 30)->stdout;
        $failures = json_decode($output, true, flags: JSON_THROW_ON_ERROR)['failures'] ?? null;
        if (!is_array($failures)) {
            throw new \RuntimeException('The web frontend build check returned no result.');
        }
        if ($failures !== []) {
            throw new \RuntimeException('The application image carries no complete web frontend build (' . implode('; ', $failures)
                . '); build ui/web into public/ before building the images.');
        }
    }

    /**
     * @param array<string,mixed> $state
     * @return array{memTotalBytes:?int,swapTotalBytes:?int}
     */
    private function requireHostMemory(array $state): array
    {
        $receipt = $this->directory . '/host-memory-resources.json';
        if (is_file($receipt) && !ResourceLedger::recover($receipt, $this->runtime->environment, $this->runtime->configuration->budgets->seconds('cleanup'))->successful()) {
            throw new \RuntimeException('Host memory observation recovery remains incomplete: ' . $receipt);
        }
        $layout = ApplicationLayout::fromArray($this->deploymentState()['layout']);
        $program = 'require ' . var_export($layout->path('vendor/autoload.php'), true)
            . '; echo json_encode(new \Baander\DevQualification\Fixtures\Qualification\HostSampler("/host/proc")->memory(), JSON_THROW_ON_ERROR);';
        $output = DisposableContainer::run($this->docker, $receipt, [
            '--network', 'none', '--read-only', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--security-opt', 'label=disable',
            '--mount', 'type=bind,src=/proc,dst=/host/proc,readonly', ...HostSampler::harnessLabel('probe'), '--entrypoint', 'php', $state['images']['app'], '-d', 'memory_limit=32M', '-r', $program,
        ], $this->runtime->environment, $this->runtime->configuration->budgets->seconds('cleanup'), timeout: 30)->stdout;
        $memory = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($memory)) {
            throw new \RuntimeException('Host memory observation is invalid.');
        }
        $memory = ['memTotalBytes' => is_int($memory['memTotalBytes'] ?? null) ? $memory['memTotalBytes'] : null, 'swapTotalBytes' => is_int($memory['swapTotalBytes'] ?? null) ? $memory['swapTotalBytes'] : null];
        self::assertHostMemory($memory, $this->configuration['host']['constraintBytes']);
        return $memory;
    }

    /** @return array<string,mixed> */
    public function stop(bool $cleanup = false): array
    {
        $state = $this->state();
        if ($state['phase'] === 'cleaned') {
            return $this->report();
        }
        if ($cleanup) {
            self::assertBorrowersCleaned($state, $this->directory);
        }
        foreach (glob($this->directory . '/runs/*/observer-resources.json') ?: [] as $observerReceipt) {
            $recovered = ResourceLedger::recover($observerReceipt, $this->runtime->environment, $this->runtime->configuration->budgets->seconds('cleanup'));
            if (!$recovered->successful()) {
                throw new \RuntimeException('Observer recovery remains incomplete: ' . $observerReceipt);
            }
        }
        $deployment = $this->deploymentState();
        $neverStarted = in_array($state['phase'], ['preparing', 'prepared'], true);
        $started = time() - 1;
        $before = $this->containers();
        $operatorBoundary = $this->operatorInventory();
        try {
            if ($deployment['phase'] !== 'stopped') {
                $this->preset()->stop();
            }
        } catch (\Throwable $error) {
            $state['shutdownOperatorMeasurements'] = $this->operatorMeasurements($operatorBoundary, ['status' => 1, 'recover' => 1]);
            $state['shutdownFailure'] = $error->getMessage();
            $this->save($state);
            foreach ($state['runs'] as $directory) {
                if (is_file($directory . '/evidence.json')) {
                    $evidence = AtomicFile::readJson($directory . '/evidence.json');
                    $evidence['operatorMeasurements']['shutdown'] = $state['shutdownOperatorMeasurements'];
                    AtomicFile::writeJson($directory . '/evidence.json', $evidence);
                }
            }
            throw $error;
        }
        $newShutdownOperators = $this->operatorMeasurements($operatorBoundary, ['status' => 1, 'recover' => 1]);
        $shutdownOperators = $state['shutdownOperatorMeasurements'] ?? $newShutdownOperators;
        if (isset($state['shutdownOperatorMeasurements']) && $newShutdownOperators['receipts'] !== []) {
            $shutdownOperators['receipts'] = [...$shutdownOperators['receipts'], ...$newShutdownOperators['receipts']];
            $shutdownOperators['until'] = max($shutdownOperators['until'], $newShutdownOperators['until']);
            $shutdownOperators['boundaryVerified'] = $shutdownOperators['boundaryVerified'] && $newShutdownOperators['boundaryVerified'];
        }
        $workers = new StateStore($this->directory . '/deployment')->workers()->load();
        $retained = true;
        foreach ($deployment['configuration']['volumes'] as $volume) {
            $retained = $this->ownedVolume($volume, $deployment['owner']) && $retained;
        }
        $events = $this->docker->run(['events', '--since', (string) $started, '--until', (string) (time() + 1), '--filter', 'type=container', '--format', '{{json .}}'], timeout: 30)->stdout;
        AtomicFile::write($this->directory . '/shutdown-events.jsonl', $events);
        $normal = self::normalExits($before, $events);
        $shutdown = $state['shutdown'] ?? ['normalExit' => $normal, 'pairRetired' => self::pairRetired($workers), 'dataVolumesRetained' => $retained, 'fixturesRemoved' => false];
        if ($cleanup) {
            if (!$shutdown['pairRetired'] || (!$retained && !$neverStarted)) {
                throw new \RuntimeException('Fixture cleanup requires confirmed worker retirement and owned data-volume retention.');
            }
            $volumes = array_unique([...array_values($deployment['configuration']['volumes']), ...$deployment['configurationVolumes']]) |> array_values(...);
            foreach ($volumes as $volume) {
                if ($this->ownedVolume($volume, $deployment['owner'])) {
                    $this->docker->run(['volume', 'rm', $volume]);
                }
            }
            $source = new ResourceLedger($this->directory . '/source-volume.json', $this->docker, $this->runtime->environment)->cleanup($this->runtime->configuration->budgets->seconds('cleanup'));
            $imageReceipt = $state['images']['ownershipReceipt'] ?? $this->directory . '/images/image-ownership.json';
            $images = !isset($state['borrowedFrom']) && is_file($imageReceipt) ? new ImageLedger($imageReceipt, $this->docker)->cleanup($this->docker) : null;
            if (!$source->successful() || ($images !== null && !$images->successful())) {
                throw new \RuntimeException('Owned fixture resource cleanup is incomplete; retain receipts for recovery.');
            }
            $shutdown['fixturesRemoved'] = true;
        }
        $state['phase'] = $cleanup ? 'cleaned' : 'stopped';
        $state['shutdown'] = $shutdown;
        $state['shutdownOperatorMeasurements'] = $shutdownOperators;
        $this->save($state);
        foreach ($state['runs'] as $directory) {
            if (is_file($directory . '/evidence.json')) {
                $evidence = AtomicFile::readJson($directory . '/evidence.json');
                $evidence['cleanup'] = $shutdown;
                $evidence['operatorMeasurements']['shutdown'] = $shutdownOperators;
                AtomicFile::writeJson($directory . '/evidence.json', $evidence);
            }
        }
        return $this->report();
    }

    /** @return array<string,mixed> */
    public function report(): array
    {
        $state = $this->state();
        $runs = [];
        foreach ($state['runs'] as $key => $directory) {
            if (is_file($directory . '/receipt.json') && is_array(($receipt = AtomicFile::readJson($directory . '/receipt.json'))['check'] ?? null)) {
                $runs[$key] = $receipt['check'];
                AtomicFile::writeJson($directory . '/report.json', $receipt['check']);
            } elseif (is_file($directory . '/contract.json') && is_file($directory . '/evidence.json')) {
                $result = RunReport::evaluate(RunContract::fromArray(AtomicFile::readJson($directory . '/contract.json')), $directory . '/samples.jsonl', AtomicFile::readJson($directory . '/evidence.json'));
                AtomicFile::writeJson($directory . '/report.json', $result);
                $runs[$key] = $result;
            } else {
                $runs[$key] = ['status' => 'incomplete', 'receipt' => $directory . '/receipt.json'];
            }
        }
        return $this->publicState($state) + ['reports' => $runs, 'limits' => ['singleDeploymentOnly' => true, 'acceptedConfigurationRequiresThreeFreshRepeats' => true,
            'claimAlsoRequiresRestartRecoveryDeploymentReplacementAndInsufficientMemoryEvidence' => true]];
    }

    /** The web server accepted a control request but returned no answer; a later request can still succeed. */
    public static function unansweredControlRequest(string $output): bool
    {
        return str_contains($output, 'the web server closed the control connection without answering')
            || preg_match('/the web server did not answer within [0-9.]+ seconds/', $output) === 1;
    }

    /**
     * Keeps the evidence that explains a failed start before teardown removes the containers.
     *
     * @param list<array<string,mixed>> $inspections
     * @return list<array<string,mixed>>
     */
    public static function serviceStates(array $inspections): array
    {
        return array_map(static fn(array $container): array => [
            'name' => ltrim((string) ($container['Name'] ?? ''), '/'),
            'service' => $container['Config']['Labels']['com.docker.compose.service'] ?? null,
            'running' => $container['State']['Running'] ?? null,
            'exitCode' => $container['State']['ExitCode'] ?? null,
            'oomKilled' => $container['State']['OOMKilled'] ?? null,
            'health' => $container['State']['Health']['Status'] ?? null,
            'healthLog' => array_map(
                static fn(array $probe): array => ['exitCode' => $probe['ExitCode'] ?? null, 'output' => substr((string) ($probe['Output'] ?? ''), 0, 512)],
                array_slice($container['State']['Health']['Log'] ?? [], -3),
            ),
        ], $inspections);
    }

    /**
     * The worker lifecycle saves its record before creating anything, so a missing record means no pair ever existed.
     *
     * @param array<string,mixed>|null $workers
     */
    public static function pairRetired(?array $workers): bool
    {
        return $workers === null || ($workers['phase'] ?? null) === 'retired';
    }

    /** @param list<array<string,mixed>> $containers */
    public static function normalExits(array $containers, string $events): bool
    {
        $expected = [];
        foreach ($containers as $container) {
            if (($container['State']['Running'] ?? false) && isset($container['Id'])) {
                $expected[$container['Id']] = false;
            }
        }
        foreach (explode("\n", trim($events)) as $line) {
            if ($line === '') {
                continue;
            }
            $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $id = $event['Actor']['ID'] ?? $event['id'] ?? null;
            if (($event['Action'] ?? $event['status'] ?? null) === 'die' && isset($expected[$id])) {
                $expected[$id] = in_array((string) ($event['Actor']['Attributes']['exitCode'] ?? ''), ['0', '143'], true);
            }
        }
        return $expected !== [] && !in_array(false, $expected, true);
    }

    /** @param array<string,mixed> $dataset
     * @return array<string,mixed>
     */
    public static function renamePlan(array $dataset, string $scenario, int $repeat, ?string $currentPath = null): array
    {
        $songs = array_filter($dataset['files'], static fn(array $file): bool => $file['kind'] === 'song') |> array_values(...);
        if (count($songs) !== 2000 || !in_array($scenario, RunContract::PLAYER_SCENARIOS, true) || $repeat < 1 || $repeat > 3) {
            throw new \InvalidArgumentException('A file change requires the complete dataset and a declared playback scenario.');
        }
        $song = $songs[1999];
        $extension = pathinfo($song['path'], PATHINFO_EXTENSION);
        $target = dirname($song['path']) . '/' . pathinfo($song['path'], PATHINFO_FILENAME) . '-' . $scenario . '-' . $repeat . '.' . $extension;
        $source = $currentPath ?? $song['path'];
        return ['kind' => 'rename-with-unchanged-content', 'originalPath' => $song['path'], 'source' => $source, 'target' => $target,
            'sourceSidecar' => substr($source, 0, -strlen($extension) - 1) . '.lrc', 'targetSidecar' => substr($target, 0, -strlen($extension) - 1) . '.lrc', 'expectedHash' => $song['hash']];
    }

    public static function renameProgram(): string
    {
        return <<<'CODE'
$change = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$root = $argv[1];
foreach (['source', 'target', 'sourceSidecar', 'targetSidecar'] as $key) {
    $relative = $change[$key];
    if (!is_string($relative) || str_starts_with($relative, '/') || in_array('..', explode('/', $relative), true) || str_contains($relative, "\0")) { throw new RuntimeException('Invalid fixture path.'); }
    $change[$key] = $root . '/' . $relative;
}
foreach (['source', 'sourceSidecar'] as $key) { if (!is_file($change[$key]) || is_link($change[$key])) { throw new RuntimeException('Fixture source is missing or linked.'); } }
foreach (['target', 'targetSidecar'] as $key) { if (file_exists($change[$key]) || is_link($change[$key])) { throw new RuntimeException('Fixture rename target already exists.'); } }
$before = hash_file('xxh3', $change['source']);
if ($before !== $change['expectedHash']) { throw new RuntimeException('Fixture content changed before rename.'); }
if (!rename($change['source'], $change['target'])) { throw new RuntimeException('Cannot rename fixture media.'); }
if (!rename($change['sourceSidecar'], $change['targetSidecar'])) { rename($change['target'], $change['source']); throw new RuntimeException('Cannot rename fixture sidecar.'); }
$after = hash_file('xxh3', $change['target']);
if ($after !== $before || file_exists($change['source'])) { throw new RuntimeException('Fixture rename verification failed.'); }
echo json_encode(['beforeHash'=>$before,'afterHash'=>$after,'sourceAbsent'=>true,'sidecarMoved'=>true], JSON_THROW_ON_ERROR);
CODE;
    }

    /** @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function renameSource(array &$state, string $scenario, int $repeat, string $directory): array
    {
        $change = self::renamePlan($this->dataset(), $scenario, $repeat, $state['changedSourcePath'] ?? null);
        $change['catalogBefore'] = $this->songAtPath($change['source']);
        $state['pendingRename'] = $change;
        $this->save($state);
        $measurement = $this->helperMeasurement('rename-source', $state['images']['app']);
        $output = DisposableContainer::run($this->docker, $directory . '/file-change-resource.json', [
            '--network', 'none', '--read-only', '--user', '0:0', '--cap-drop', 'ALL', '--cgroupns', 'private', '--entrypoint', 'php',
            '--mount', 'type=volume,src=' . $state['effectiveDeployment']['volumes']['media'] . ',dst=/source',
            $state['images']['app'], '-d', 'memory_limit=64M', '-r', $measurement['bootstrap'] . "\n" . self::renameProgram(), '/source',
        ], $this->runtime->environment, $this->runtime->configuration->budgets->seconds('cleanup'), input: json_encode($change, JSON_THROW_ON_ERROR), timeout: 30, onCompletion: $measurement['onCompletion'])->stdout;
        $change['filesystem'] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $state['changedSourcePath'] = $change['target'];
        unset($state['pendingRename']);
        $this->save($state);
        AtomicFile::writeJson($directory . '/file-change.json', $change);
        return $change;
    }

    /** @param array<string,mixed> $change */
    private function verifyRenamedSource(array $change): bool
    {
        $after = $this->songAtPath($change['target']);
        if ($after['publicId'] !== $change['catalogBefore']['publicId'] || $after['hash'] !== $change['catalogBefore']['hash']) {
            throw new \RuntimeException('Scanned rename did not preserve the song identity and content hash.');
        }
        return true;
    }

    /** @return array<string,mixed> */
    private function songAtPath(string $relative): array
    {
        $deployment = $this->deploymentState();
        $environment = $deployment['configuration']['environment'];
        $path = str_replace("'", "''", '/storage/media/' . $relative);
        $sql = "SELECT coalesce(jsonb_agg(jsonb_build_object('publicId', public_id, 'hash', hash, 'path', path)), '[]'::jsonb) FROM songs WHERE path = '{$path}'";
        $rows = json_decode(trim($this->docker->compose($deployment['configuration']['name'], $deployment['composeFile'], ['exec', '-T', ...HostSampler::harnessLabel('probe'), 'postgres', 'psql', '-X', '-qAt', '-v', 'ON_ERROR_STOP=1', '-U', $environment['DB_USERNAME'], '-d', $environment['DB_DATABASE']], input: $sql)->stdout), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($rows) || count($rows) !== 1) {
            throw new \RuntimeException('Expected exactly one owned fixture song at the changed path.');
        }
        return $rows[0];
    }

    /** @return array<string,mixed> */
    public static function copyOverlapProof(string $directory, float $metadataCompletedEpoch, int $players): array
    {
        $output = @file_get_contents($directory . '/maintenance.stdout');
        if (!is_string($output) || preg_match('/^BAANDER_MAINTENANCE_START:([0-9.]+)$/m', $output, $start) !== 1
            || preg_match('/^BAANDER_MAINTENANCE_FINISH:([0-9.]+)$/m', $output, $end) !== 1) {
            return ['observed' => false, 'reason' => 'Maintenance command timestamps are missing.'];
        }
        $from = (float) $start[1];
        $commandFinished = (float) $end[1];
        if (!is_finite($metadataCompletedEpoch) || $metadataCompletedEpoch < $commandFinished || $commandFinished < $from) {
            return ['observed' => false, 'reason' => 'Observed metadata completion is missing or precedes command dispatch.'];
        }
        $lastPending = null;
        $database = @fopen($directory . '/database.jsonl', 'rb');
        if ($database !== false) {
            try {
                while (($line = fgets($database, 1048577)) !== false) {
                    $observation = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    $epoch = $observation['epochSeconds'] ?? null;
                    if (!is_numeric($epoch) || $epoch < $from || $epoch >= $metadataCompletedEpoch) {
                        continue;
                    }
                    foreach ($observation['snapshot']['jobs']['groups'] ?? [] as $group) {
                        if (in_array($group['name'] ?? null, self::METADATA_JOBS, true)
                            && in_array($group['status'] ?? null, ['queued', 'running'], true) && ($group['count'] ?? 0) > 0) {
                            $lastPending = max($lastPending ?? $from, (float) $epoch);
                        }
                    }
                }
            } finally {
                fclose($database);
            }
        }
        if ($lastPending === null) {
            return ['observed' => false, 'reason' => 'Pending or running metadata work was not observed before completion.'];
        }
        $until = $lastPending;
        $launches = 0;
        $native = @fopen($directory . '/native.jsonl', 'rb');
        if ($native !== false) {
            while (($line = fgets($native, 65537)) !== false) {
                $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (($event['at'] ?? 0) >= $from && $event['at'] <= $until
                    && NativeAudit::classify($event['executable'], $event['arguments']) === 'copy') {
                    ++$launches;
                }
            }
            fclose($native);
        }
        $peak = 0;
        $samples = @fopen($directory . '/samples.jsonl', 'rb');
        if ($samples !== false) {
            while (($line = fgets($samples, HostSampler::MAX_LINE_BYTES + 1)) !== false) {
                $sample = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (($sample['epochSeconds'] ?? 0) < $from || $sample['epochSeconds'] > $until) {
                    continue;
                }
                $copies = 0;
                foreach ($sample['processes'] as $process) {
                    if (str_starts_with(basename($process['executable'] ?? ''), 'ffmpeg')
                        && preg_match('/(?:^|\s)-(?:c|codec)(?::[av](?::[0-9]+)?)?\s+copy(?:\s|$)/', $process['command'] ?? '') === 1) {
                        ++$copies;
                    }
                }
                $peak = max($peak, $copies);
            }
            fclose($samples);
        }
        return ['observed' => $launches >= $players, 'copyLaunchesDuringMaintenance' => $launches,
            'sampledSimultaneousCopyProcessesLowerBound' => $peak, 'maintenanceStartedEpoch' => $from,
            'maintenanceCommandFinishedEpoch' => $commandFinished, 'maintenanceFinishedEpoch' => $metadataCompletedEpoch,
            'lastPendingMetadataEpoch' => $lastPending];
    }

    /**
     * The job the metadata sync queued after the library scans. `app:metadata:sync` without a
     * source queues one job per library plus one for the artist sync and one for the person sync.
     *
     * @param list<array<string,mixed>> $results The maintenance documents: one per library scan, then the sync.
     */
    public static function metadataSyncJob(array $results, int $libraries): string
    {
        $dispatch = $results[$libraries] ?? [];
        if (($dispatch['jobsDispatched'] ?? null) !== $libraries + 2 || !is_string($dispatch['jobId'] ?? null) || $dispatch['jobId'] === '') {
            throw new \RuntimeException('Normal metadata synchronization did not dispatch one job per fixture library plus the artist and person syncs.');
        }
        return $dispatch['jobId'];
    }

    /** @return list<array<string,mixed>> */
    public static function parseMaintenanceLog(string $path): array
    {
        $content = file_get_contents($path, length: 1048577);
        if ($content === false || strlen($content) > 1048576) {
            throw new \RuntimeException('Normal maintenance output is missing or exceeds its bounded receipt.');
        }
        $content = preg_replace('/^BAANDER_MAINTENANCE_(?:START|FINISH):[0-9.]+\R/m', '', $content);
        $documents = explode('BAANDER_MAINTENANCE_RESULT_END', $content);
        if (count($documents) !== 5 || array_pop($documents) |> trim(...) !== '') {
            throw new \RuntimeException('Normal maintenance output did not contain all four command receipts.');
        }
        return array_map(static function (string $document): array {
            $value = json_decode(trim($document), true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($value)) {
                throw new \RuntimeException('Invalid maintenance command JSON.');
            }
            return $value;
        }, $documents);
    }

    /** @param array<string,mixed> $state */
    private function startMaintenance(array $state, string $directory): RunningProcess
    {
        $deployment = $this->deploymentState();
        $home = ApplicationLayout::fromArray($deployment['layout']);
        $commands = ['set -eu', "printf 'BAANDER_MAINTENANCE_START:%s\\n' \"$(date +%s.%N)\""];
        foreach ($state['provision']['libraries'] as $library) {
            $id = $library['publicId'];
            if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]+$/D', $id) !== 1) {
                throw new \RuntimeException('Invalid owned library identifier.');
            }
            $commands[] = 'php ' . escapeshellarg($home->path('bin/console')) . ' app:library:scan ' . escapeshellarg($id) . ' --json --no-interaction';
            $commands[] = "printf '\\nBAANDER_MAINTENANCE_RESULT_END\\n'";
        }
        $commands[] = 'php ' . escapeshellarg($home->path('bin/console')) . ' app:metadata:sync --json --no-interaction';
        $commands[] = "printf '\\nBAANDER_MAINTENANCE_RESULT_END\\n'";
        $commands[] = "printf 'BAANDER_MAINTENANCE_FINISH:%s\\n' \"$(date +%s.%N)\"";
        return $this->docker->start(
            ['compose', '--project-name', $deployment['configuration']['name'], '--file', $deployment['composeFile'], 'exec', '-T', ...HostSampler::harnessLabel('workload'), 'web', 'timeout', '--signal=TERM', '--kill-after=10s', (string) $this->configuration['maintenanceDeadlineSeconds'], 'sh', '-ec', implode("\n", $commands)],
            timeout: $this->configuration['maintenanceDeadlineSeconds'],
            logPath: $directory . '/maintenance.stdout',
            stderrLogPath: $directory . '/maintenance.stderr',
        );
    }

    /** @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function browserConfiguration(array $state, string $scenario, string $directory, int $players): array
    {
        $catalog = $state['playbackSlots'];
        // Recovery and insufficient-memory runs play the original-overlap workload; one player keeps the first slot.
        $selected = array_slice(match ($scenario) {
            'original-overlap', 'recovery', 'insufficient-memory' => $catalog['originalVideos'],
            'fresh-copy-overlap' => $catalog['copyVideos'],
            'mixed-overlap' => [$catalog['music'], $catalog['originalVideos'][0]],
            default => throw new \InvalidArgumentException('Unknown browser workload.'),
        }, 0, $players);
        $users = AtomicFile::readJson($this->directory . '/users.json');
        $offset = ['fresh-copy-overlap' => 2, 'mixed-overlap' => 4][$scenario] ?? 0;
        $slots = [];
        foreach ($selected as $index => $item) {
            $audio = isset($item['songPublicId']);
            $slots[] = ['kind' => $audio ? 'audio' : 'video', 'publicId' => $audio ? $item['songPublicId'] : $item['videoPublicId'],
                'pagePath' => $audio ? '/music/albums/' . $item['albumPublicId'] : '/movies/' . $item['moviePublicId'], 'songTitle' => $item['title'],
                'expectedDelivery' => $scenario === 'fresh-copy-overlap' ? 'copy' : 'original',
                'email' => $users[$offset + $index]['email'], 'password' => $users[$offset + $index]['password']];
        }
        return ['baseURL' => $state['effectiveDeployment']['origin'], 'scenario' => $scenario, 'durationSeconds' => $this->configuration['durationSeconds'],
            'players' => $players, 'slots' => $slots, 'outputPath' => $directory . '/browser.jsonl', 'readyPath' => $directory . '/browser-ready.json', 'stopPath' => $directory . '/browser-stop',
            'startupTimeoutSeconds' => 180] + (isset($this->configuration['chromiumExecutablePath']) ? ['chromiumExecutablePath' => $this->configuration['chromiumExecutablePath']] : []);
    }

    /** @param array<string,mixed> $state */
    private function contract(array $state, string $scenario, float $started, int $players): RunContract
    {
        $deployment = $this->deploymentState();
        // Deployment services and worker units run without a container memory limit; only the harness's own observer keeps one.
        $limits = array_fill_keys(['web', 'redis', 'gateway', 'postgres', 'control', 'execution'], ['memoryMaxBytes' => 'max']);
        $limits['observer'] = ['memoryMaxBytes' => $this->configuration['observerMemoryMiB'] * 1024 ** 2];
        $schedule = [['atSeconds' => 0, 'action' => $scenario === 'cold-startup' ? 'start-stack-provision-and-normal-scan' : 'start-normal-scan-before-browser'], ['atSeconds' => 0, 'action' => 'normal-metadata-sync-after-scan']];
        if ($scenario === 'recovery') {
            $schedule[] = ['atSeconds' => 0, 'action' => 'stop-postgresql-for-' . self::POSTGRES_OUTAGE_SECONDS . '-seconds-after-dispatch-then-restart'];
        }
        return RunContract::fromArray(['version' => 2, 'scenario' => $scenario, 'capability' => $deployment['configuration']['capability'], 'size' => $deployment['configuration']['size'],
            'players' => $players, 'imageId' => $state['images']['app'],
            'startedMonotonic' => $started, 'sampleIntervalSeconds' => Observer::SAMPLE_INTERVAL_SECONDS, 'maxSampleGapSeconds' => 3, 'durationSeconds' => $scenario === 'cold-startup' ? self::COLD_MINIMUM_SECONDS : $this->configuration['durationSeconds'],
            'maintenanceDeadlineSeconds' => $this->configuration['maintenanceDeadlineSeconds'], 'requiredRoles' => array_keys($limits), 'configuredLimits' => $limits,
            'dataset' => ['songs' => 2000, 'movies' => 50, 'episodes' => 250, 'preparedBeforeRun' => true, 'fixtureDigest' => $state['datasetDigest']],
            'schedule' => $schedule,
            'host' => $this->configuration['host'],
            'initialConditions' => ['catalog' => $scenario === 'cold-startup' ? 'empty-catalog-first-import' : 'previously-imported-catalog',
                'filesystemCache' => 'not-cleared-generation-may-have-warmed-page-cache', 'overlayDigest' => $state['images']['manifestDigest'],
                'sourceRevision' => $state['images']['manifest']['sourceRevision']],
            'deploymentOwner' => $deployment['owner'],
            'workerNamespace' => $state['effectiveDeployment']['name'], 'operatorImageId' => $state['images']['operator'], 'workerImageId' => $state['images']['worker']]);
    }

    /** @param array<string,mixed> $receipt
     * @return array<string,mixed>
     */
    private function evidence(RunContract $contract, array $receipt): array
    {
        $playback = [];
        foreach ($receipt['browser']['slots'] ?? [] as $slot) {
            $playback[] = ['id' => (string) $slot['index'], 'observedSeconds' => $slot['measuredSeconds'], 'progressSeconds' => $slot['totalPositionAdvanceSeconds'],
                'progressObservations' => $slot['samples'], 'stalls' => ($slot['passed'] ?? false) ? 0 : 1,
                'stalled' => array_intersect($slot['failures'] ?? [], self::STALL_FAILURES) !== []];
        }
        $failures = [];
        if (($receipt['metadataProof']['complete'] ?? false) !== true) {
            $failures[] = 'Scenario-scoped metadata refresh requests were not completely verified.';
        }
        if ($contract->toArray()['scenario'] === 'fresh-copy-overlap' && ($receipt['copyMaintenanceOverlap']['observed'] ?? false) !== true) {
            $failures[] = 'A fresh copy launch per player during maintenance was not observed.';
        }
        if ($contract->requiresPlayback() && ($receipt['changedFileDiscoveryExercised'] ?? false) !== true) {
            $failures[] = 'Changed-file discovery was not verified.';
        }
        if ($receipt['failure'] !== null) {
            $failures[] = $receipt['failure'];
        } elseif ($contract->requiresPlayback() && ($receipt['browser']['passed'] ?? false) !== true) {
            $failures[] = 'Browser playback did not pass.';
        }
        return ['contractFingerprint' => $contract->fingerprint(), 'completedMonotonic' => $receipt['completedMonotonic'] ?? null, 'playback' => $playback,
            'queues' => $receipt['maintenance'] ?? [], 'operatorMeasurements' => ['workload' => $receipt['operatorMeasurements'] ?? null], 'helperMeasurements' => $receipt['helperMeasurements'] ?? null, 'metadataProof' => $receipt['metadataProof'] ?? null, 'nativeAudit' => $receipt['nativeAudit'] ?? ['complete' => false, 'forbiddenLaunches' => null],
            'oomKilledContainers' => $receipt['oomKilledContainers'] ?? null, 'recovery' => $receipt['recovery'] ?? null,
            'unexpectedExits' => [...$failures, ...($receipt['unexpectedExits'] ?? [])], 'cleanup' => ['normalExit' => false, 'pairRetired' => false, 'dataVolumesRetained' => false, 'fixturesRemoved' => false]];
    }

    /** @return array<string,string> */
    private function operatorInventory(bool $helpers = false): array
    {
        $files = [];
        foreach (glob($this->directory . ($helpers ? '/deployment/helper-measurements/*/*.json' : '/deployment/workers/*/operator-measurements/*.json')) ?: [] as $path) {
            PrivateDirectory::assertNoSymlinks($path);
            $hash = hash_file('sha256', $path);
            if ($hash === false) {
                throw new \RuntimeException('Cannot identify operator measurement receipt.');
            }
            $files[substr($path, strlen($this->directory) + 1)] = $hash;
        }
        if (count($files) > 4096) {
            throw new \RuntimeException('Operator measurement inventory exceeds its bound.');
        }
        return $files;
    }

    /** @param array<string,string>|null $boundary
     * @param array<string,int> $requiredActions
     * @return array<string,mixed>
     */
    private function operatorMeasurements(?array $boundary, array $requiredActions, ?float $from = null, ?float $until = null, bool $helpers = false): array
    {
        $inventory = $this->operatorInventory($helpers);
        $errors = [];
        if ($boundary === null) {
            $errors[] = 'No operator measurement boundary was captured by this run.';
            $boundary = $inventory;
        }
        foreach ($boundary as $path => $hash) {
            if (($inventory[$path] ?? null) !== $hash) {
                $errors[] = 'A pre-existing operator receipt changed or disappeared.';
            }
        }
        $receipts = [];
        foreach (array_diff_key($inventory, $boundary) as $relative => $hash) {
            $path = $this->directory . '/' . $relative;
            if (filesize($path) > 65536) {
                $errors[] = 'Operator receipt exceeds its bound.';
                continue;
            }
            $document = AtomicFile::readJson($path);
            $pattern = $helpers ? '~/helper-measurements/([^/]+)/([a-z-]+)-([a-f0-9]{32})\.json$~D' : '~/([^/]+)/operator-measurements/([a-z-]+)-([a-f0-9]{32})\.json$~D';
            if (preg_match($pattern, $relative, $match) !== 1
                || ($document['bootId'] ?? null) !== $match[1] || ($document['action'] ?? null) !== $match[2] || ($document['nonce'] ?? null) !== $match[3]) {
                $errors[] = 'Operator receipt path does not bind its invocation identity.';
            }
            $document['receiptPath'] = $relative;
            $document['receiptSha256'] = $hash;
            $receipts[] = $document;
        }
        $worker = new StateStore($this->directory . '/deployment')->workers()->load();
        $deployment = $this->deploymentState();
        $times = array_filter(array_column($receipts, 'startedMonotonic'), static fn(mixed $value): bool => is_int($value) || is_float($value)) |> array_values(...);
        $ends = array_filter(array_column($receipts, 'finishedMonotonic'), static fn(mixed $value): bool => is_int($value) || is_float($value)) |> array_values(...);
        $context = ['namespace' => $deployment['configuration']['name'], 'bootId' => $helpers ? $deployment['owner'] : ($worker['boot_id'] ?? ''),
            'operatorImage' => $deployment['images']['operator']['id'] ?? null, 'workerImage' => $deployment['images']['worker']['id'] ?? null];
        if ($helpers) {
            $context['actionImages'] = array_map(static fn(string $role): string => $deployment['images'][$role]['id'] ?? throw new \RuntimeException('Helper image identity is unavailable.'), Preset::helperRoles(true) + Preset::helperRoles(false));
        }
        return ['boundaryVerified' => $errors === [], 'collectionErrors' => $errors, 'receipts' => $receipts, 'requiredActions' => $requiredActions,
            'from' => $from ?? ($times === [] ? 0.0 : min($times)), 'until' => $until ?? ($ends === [] ? 0.0 : max($ends)),
            'context' => $context];
    }

    /** @return array{bootstrap:string,onCompletion:\Closure,path:string} */
    private function helperMeasurement(string $action, string $image): array
    {
        $deployment = $this->deploymentState();
        return ContainerMeasurement::prepare(['directory' => $this->directory . '/deployment/helper-measurements/' . $deployment['owner'],
            'namespace' => $deployment['configuration']['name'], 'boot_id' => $deployment['owner']], $action, $image);
    }

    private function operatorCheckpoint(): void
    {
        $store = new StateStore($this->directory . '/deployment')->workers();
        $worker = $store->load() ?? throw new \RuntimeException('Worker operator readiness checkpoint has no saved deployment.');
        $result = new Lifecycle($store, $this->runtime->executor, $this->runtime->environment)->invoke($worker, 'readiness');
        if (($result['readiness'] ?? null) !== 'ready') {
            throw new \RuntimeException('Worker operator readiness checkpoint did not pass.');
        }
    }

    /** @param array<string,mixed> $state
     * @param array<string,mixed> $receipt
     * @return array<string,mixed>
     */
    private function finishObservation(array $state, Observer $observer, string $directory, array $receipt): array
    {
        try {
            $completed = $observer->update($this->roles(), 'measured');
            $receipt['completedMonotonic'] = $completed['monotonic'];
            $receipt['completedEpochSeconds'] = $completed['epochSeconds'];
        } catch (\Throwable $error) {
            $receipt['observerError'] = $error->getMessage();
        }
        try {
            $receipt['observer'] = $observer->stop();
            if (!is_file($directory . '/host-raw.jsonl')) {
                throw new \RuntimeException('Observer did not produce a sample stream.');
            }
            Observer::extractPhase($directory . '/host-raw.jsonl', $directory . '/samples.jsonl', 'measured');
            $input = fopen($directory . '/samples.jsonl', 'rb');
            if ($input !== false) {
                while (($line = fgets($input, HostSampler::MAX_LINE_BYTES + 1)) !== false) {
                    $sample = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    $receipt['completedMonotonic'] = max($receipt['completedMonotonic'] ?? 0, $sample['monotonic']);
                }
                fclose($input);
            }
        } catch (\Throwable $error) {
            $receipt['observerError'] = $error->getMessage();
        }
        try {
            $receipt['nativeAudit'] = $this->nativeJournal($state, $directory, $receipt['nativeBefore'] ?? false, $receipt['nativeAfter'] ?? false);
        } catch (\Throwable $error) {
            $receipt['nativeAudit'] = ['complete' => false, 'forbiddenLaunches' => null, 'errors' => [$error->getMessage()]];
        }
        try {
            $receipt['operatorMeasurements'] = $this->operatorMeasurements(
                $receipt['operatorBoundary'] ?? null,
                $receipt['operatorRequiredActions'] ?? [],
                $receipt['started']['monotonic'] ?? 0,
                $receipt['completedMonotonic'] ?? 0,
            );
        } catch (\Throwable $error) {
            $receipt['operatorMeasurements'] = ['boundaryVerified' => false, 'collectionErrors' => [$error->getMessage()]];
        }
        try {
            $required = array_fill_keys(array_keys(Preset::helperRoles(($receipt['scenario'] ?? null) === 'cold-startup')), 1);
            $receipt['helperMeasurements'] = $this->operatorMeasurements(
                $receipt['helperBoundary'] ?? null,
                $required,
                $receipt['started']['monotonic'] ?? 0,
                $receipt['completedMonotonic'] ?? 0,
                true,
            );
        } catch (\Throwable $error) {
            $receipt['helperMeasurements'] = ['boundaryVerified' => false, 'collectionErrors' => [$error->getMessage()]];
        }
        try {
            $receipt['oomKilledContainers'] = $this->oomKilledContainers((float) ($receipt['started']['epochSeconds'] ?? 0));
        } catch (\Throwable $error) {
            $receipt['oomKilledContainers'] = null;
            $this->unexpectedExits[] = 'Container OOM events could not be read: ' . $error->getMessage();
        }
        try {
            $receipt['metadataProof'] = $this->metadataProof($state, $directory, $receipt['started']['epochSeconds'] ?? 0, $receipt['completedEpochSeconds'] ?? 0);
        } catch (\Throwable $error) {
            $receipt['metadataProof'] = ['complete' => false, 'errors' => [$error->getMessage()]];
        }
        $receipt['unexpectedExits'] = array_unique($this->unexpectedExits) |> array_values(...);
        $receipt['webControlRetries'] = $this->webControlRetries;
        if (($receipt['observer']['normalExit'] ?? false) !== true) {
            $receipt['unexpectedExits'][] = 'Observer did not exit normally.';
        }
        if (isset($receipt['observerError'])) {
            $receipt['unexpectedExits'][] = $receipt['observerError'];
        }
        return $receipt;
    }

    /** @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function metadataProof(array $state, string $directory, float $from, float $until): array
    {
        $web = array_find($this->containers(), static fn(array $container): bool => ($container['Config']['Labels']['com.docker.compose.service'] ?? null) === 'web');
        if ($web === null || !isset($state['images']['metadataAuditPath'])) {
            return ['complete' => false, 'errors' => ['Metadata audit source unavailable.']];
        }
        $path = $directory . '/metadata.jsonl';
        $result = $this->docker->run(['cp', $web['Id'] . ':' . $state['images']['metadataAuditPath'], $path], check: false);
        if ($result->exitCode !== 0) {
            return ['complete' => false, 'errors' => ['Metadata journal copy failed.']];
        }
        return self::metadataCoverage($path, $this->dataset(), $from, $until);
    }

    /**
     * Whether the window holds a matched request for every song of the dataset and no request the
     * fixture refused. A metadata sync requests every song again, so each run's window holds them
     * all. An album is requested only until it is matched, so a window needs no album identity: the
     * albums holding a MusicBrainz ID, which the maintenance evidence counts, prove their matches.
     *
     * @param array<string,mixed> $dataset
     * @return array<string,mixed>
     */
    public static function metadataCoverage(string $path, array $dataset, float $from, float $until): array
    {
        $required = self::songIdentities($dataset);
        $seen = [];
        $errors = [];
        $requests = 0;
        if ($until < $from || !is_file($path) || filesize($path) > 128 * 1024 ** 2) {
            return ['complete' => false, 'errors' => ['Invalid metadata journal or observation window.']];
        }
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            return ['complete' => false, 'errors' => ['Metadata journal unavailable.']];
        }
        try {
            while (($line = fgets($stream, 65537)) !== false) {
                $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (!str_ends_with($line, "\n") || !is_numeric($event['at'] ?? null)) {
                    throw new \RuntimeException('Invalid metadata journal record.');
                }
                if ($event['at'] < $from || $event['at'] > $until) {
                    continue;
                }
                ++$requests;
                if (($event['outcome'] ?? null) !== 'matched') {
                    $errors[] = 'Unmatched metadata request within observation window.';
                    continue;
                }
                $id = $event['identity'] ?? null;
                if (is_string($id) && isset($required[$id])) {
                    $seen[$id] = true;
                }
            }
        } finally {
            fclose($stream);
        }
        $missing = array_diff_key($required, $seen);
        return ['complete' => $missing === [] && $errors === [], 'fromEpochSeconds' => $from, 'untilEpochSeconds' => $until,
            'requests' => $requests, 'requiredIdentities' => count($required), 'matchedIdentities' => count($seen),
            'missingIdentities' => array_keys($missing), 'errors' => array_unique($errors) |> array_values(...), 'journalSha256' => hash_file('sha256', $path)];
    }

    /**
     * The MusicBrainz ID of every song of the dataset, as keys.
     *
     * @param array<string,mixed> $dataset
     * @return array<string,true>
     */
    private static function songIdentities(array $dataset): array
    {
        return $dataset['files']
            |> (static fn(array $files): array => array_filter($files, static fn(array $file): bool => $file['kind'] === 'song'))
            |> (static fn(array $songs): array => array_map(static fn(array $song): string => $song['metadata']['id'], $songs))
            |> (static fn(array $identities): array => array_fill_keys($identities, true));
    }

    /** @param array<string,mixed> $state */
    private function verifyImageWrappers(array $state, string $directory): bool
    {
        $program = 'echo json_encode(["ffmpeg"=>hash_file("sha256","/usr/bin/ffmpeg"),"ffprobe"=>hash_file("sha256","/usr/bin/ffprobe")],JSON_THROW_ON_ERROR);';
        foreach (['app', 'worker', 'operator'] as $role) {
            $measurement = $this->helperMeasurement('verify-wrappers-' . ($role === 'app' ? 'application' : $role), $state['images'][$role]);
            $output = DisposableContainer::run(
                $this->docker,
                $directory . '/wrapper-' . $role . '.json',
                ['--network', 'none', '--read-only', '--cgroupns', 'private', '--entrypoint', 'php', $state['images'][$role], '-r', $measurement['bootstrap'] . "\n" . $program],
                $this->runtime->environment,
                $this->runtime->configuration->budgets->seconds('cleanup'),
                timeout: 30,
                onCompletion: $measurement['onCompletion'],
            )->stdout;
            if (json_decode($output, true, flags: JSON_THROW_ON_ERROR) != $state['images']['wrapperHashes']) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,mixed> $state */
    private function verifyNativeWrappers(array $state): bool
    {
        $seen = [];
        foreach ($this->containers() as $container) {
            $labels = $container['Config']['Labels'] ?? [];
            if (($labels['com.docker.compose.service'] ?? null) !== 'web' && !isset($labels['app.baander.worker.role'])) {
                continue;
            }
            $seen[] = $labels['com.docker.compose.service'] ?? $labels['app.baander.worker.role'];
            $program = 'echo json_encode(["ffmpeg"=>hash_file("sha256","/usr/bin/ffmpeg"),"ffprobe"=>hash_file("sha256","/usr/bin/ffprobe")],JSON_THROW_ON_ERROR);';
            $hashes = json_decode($this->docker->run(['exec', ...HostSampler::harnessLabel('probe'), $container['Id'], 'php', '-r', $program])->stdout, true, flags: JSON_THROW_ON_ERROR);
            if ($hashes != $state['images']['wrapperHashes']) {
                return false;
            }
        }
        sort($seen);
        return $seen === ['control', 'execution', 'web'];
    }

    /** @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function nativeJournal(array $state, string $directory, bool $before, bool $after): array
    {
        $web = array_find($this->containers(), static fn(array $container): bool => ($container['Config']['Labels']['com.docker.compose.service'] ?? null) === 'web');
        if ($web === null) {
            return ['complete' => false, 'forbiddenLaunches' => null, 'errors' => ['Web container unavailable for native audit.']];
        }
        $path = $directory . '/native.jsonl';
        $copy = $this->docker->run(['cp', $web['Id'] . ':' . $state['images']['nativeAuditPath'], $path], check: false);
        return NativeAudit::read($path, $before && $copy->exitCode === 0, $after, $this->deploymentState()['configuration']['capability']);
    }

    /** @return list<string> */
    private function oomKilledContainers(float $sinceEpochSeconds): array
    {
        $events = $this->docker->run(['events', '--since', (string) (int) floor($sinceEpochSeconds), '--until', (string) (time() + 1),
            '--filter', 'type=container', '--filter', 'event=oom', '--format', '{{json .}}'], timeout: 30)->stdout;
        return self::ownedOomEvents($events, $this->configuration['name'], $this->deploymentState()['owner']);
    }

    /**
     * The containers of this deployment that Docker reported an OOM kill for; the kernel counts a kill even
     * when the container has no memory limit of its own.
     *
     * @return list<string>
     */
    public static function ownedOomEvents(string $events, string $deploymentName, string $owner): array
    {
        $containers = [];
        foreach (explode("\n", trim($events)) as $line) {
            if ($line === '') {
                continue;
            }
            $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $attributes = $event['Actor']['Attributes'] ?? [];
            if (($event['Action'] ?? $event['status'] ?? null) === 'oom' && (($attributes['org.baander.preset.owner'] ?? null) === $owner
                || ($attributes['app.baander.worker.namespace'] ?? null) === $deploymentName)) {
                $containers[] = (string) ($attributes['name'] ?? $event['Actor']['ID'] ?? 'unknown');
            }
        }
        return array_unique($containers) |> array_values(...);
    }

    /** @param array<string,mixed> $state
     * @return list<string>
     */
    private function existingCopyJobs(array $state): array
    {
        $ids = [];
        foreach ($state['playbackSlots']['copyVideos'] as $video) {
            if (!is_string($video['videoPublicId'] ?? null) || preg_match('/^[A-Za-z0-9_-]+$/D', $video['videoPublicId']) !== 1) {
                throw new \RuntimeException('Invalid fixture video identity.');
            }
            $ids[] = "'" . $video['videoPublicId'] . "'";
        }
        $deployment = $this->deploymentState();
        $environment = $deployment['configuration']['environment'];
        $sql = "SELECT coalesce(jsonb_agg(j.public_id), '[]'::jsonb) FROM transcode_jobs j JOIN videos v ON v.id=j.video_id WHERE v.public_id IN (" . implode(',', $ids) . ")";
        return json_decode(trim($this->docker->compose($deployment['configuration']['name'], $deployment['composeFile'], ['exec', '-T', ...HostSampler::harnessLabel('probe'), 'postgres', 'psql', '-X', '-qAt', '-v', 'ON_ERROR_STOP=1', '-U', $environment['DB_USERNAME'], '-d', $environment['DB_DATABASE']], input: $sql)->stdout), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $browser
     * @return list<array<string,mixed>>
     */
    private function freshCopyPlans(array $browser, float $started, int $players): array
    {
        $ids = [];
        foreach ($browser['slots'] ?? [] as $slot) {
            foreach ($slot['observedDecisions'] ?? [] as $decision) {
                if (($decision['kind'] ?? null) !== 'copy' || !is_string($decision['jobId'] ?? null) || preg_match('/^[A-Za-z0-9_-]+$/D', $decision['jobId']) !== 1) {
                    throw new \RuntimeException('Fresh copy requires observed owned copy job identifiers.');
                }
                $ids[] = $decision['jobId'];
            }
        }
        $ids = array_unique($ids) |> array_values(...);
        if (count($ids) !== $players) {
            throw new \RuntimeException('Fresh copy requires one distinct owned job per player.');
        }
        $list = implode(',', array_map(static fn(string $id): string => "'" . $id . "'", $ids));
        $sql = "SELECT coalesce(jsonb_agg(jsonb_build_object('id',j.public_id,'created',extract(epoch from j.created_at),'selection',s.desired->'presentationSelection')), '[]'::jsonb) FROM transcode_jobs j JOIN transcode_runtime_state s ON s.job_id=j.id WHERE j.public_id IN ({$list})";
        $deployment = $this->deploymentState();
        $environment = $deployment['configuration']['environment'];
        $plans = json_decode(trim($this->docker->compose($deployment['configuration']['name'], $deployment['composeFile'], ['exec', '-T', ...HostSampler::harnessLabel('probe'), 'postgres', 'psql', '-X', '-qAt', '-v', 'ON_ERROR_STOP=1', '-U', $environment['DB_USERNAME'], '-d', $environment['DB_DATABASE']], input: $sql)->stdout), true, flags: JSON_THROW_ON_ERROR);
        if (count($plans) !== $players || array_any($plans, static fn(array $plan): bool => ($plan['selection']['mode'] ?? null) !== 'copy' || ($plan['created'] ?? 0) < $started - 300)) {
            throw new \RuntimeException('Copy jobs are stale or their persisted plans permit encoding.');
        }
        return $plans;
    }

    /** @return list<array<string,mixed>> */
    private function containers(): array
    {
        $deployment = $this->deploymentState();
        $ids = [];
        foreach (['org.baander.preset.owner=' . $deployment['owner'], 'app.baander.worker.namespace=' . $this->configuration['name']] as $label) {
            $ids = [...$ids, ...(preg_split('/\s+/', trim($this->docker->run(['ps', '--all', '--quiet', '--no-trunc', '--filter', 'label=' . $label])->stdout), flags: PREG_SPLIT_NO_EMPTY) ?: [])];
        }
        return $ids === [] ? [] : json_decode($this->docker->run(['inspect', ...(array_unique($ids) |> array_values(...))])->stdout, true, flags: JSON_THROW_ON_ERROR);
    }

    private function ownedVolume(string $name, string $owner): bool
    {
        $inspection = $this->docker->run(['volume', 'inspect', $name], check: false);
        if ($inspection->exitCode !== 0) {
            return false;
        }
        $volumes = json_decode($inspection->stdout, true, flags: JSON_THROW_ON_ERROR);
        if (($volumes[0]['Labels']['org.baander.preset.owner'] ?? null) !== $owner) {
            throw new \RuntimeException('Refusing foreign fixture volume: ' . $name);
        }
        return true;
    }

    /** @param array<string,mixed> $dataset */
    public static function datasetDigest(array $dataset): string
    {
        $files = array_map(static function (array $file): array {
            $identity = array_intersect_key($file, array_flip(['path', 'hash', 'size', 'duration', 'videoCodec', 'audioCodec']));
            ksort($identity, SORT_STRING);
            return $identity;
        }, $dataset['files']);
        usort($files, static fn(array $left, array $right): int => strcmp($left['path'], $right['path']));
        return hash('sha256', json_encode($files, JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $snapshot
     * @param array<string,mixed> $queues
     * @return array<string,mixed>
     */
    public static function maintenanceEvidence(array $snapshot, array $queues, float $elapsed): array
    {
        $scan = true;
        $metadata = true;
        foreach (['music' => 2000, 'movies' => 50, 'episodes' => 250] as $role => $count) {
            $library = $snapshot['libraries'][$role] ?? [];
            $scan = $scan && ($library['exists'] ?? false) === true && ($library['scanStatus'] ?? null) === 'completed'
                && ($library['missingCatalogFiles'] ?? null) === 0
                && ($library['indexedAvailableFiles'] ?? null) === $count
                && ($library['indexedFiles'] ?? null) === $count + ($library['indexedUnavailableFiles'] ?? -1) && ($library[$role === 'music' ? 'songs' : 'videos'] ?? null) === $count;
            if ($role === 'music') {
                // Only an album match writes an album's ID, so the album count proves that every album was matched.
                $metadata = $metadata && ($library['songsWithMbid'] ?? null) === 2000 && ($library['albumsWithMbid'] ?? null) === 100;
            }
        }
        $empty = true;
        foreach (['async', 'scheduler'] as $role) {
            $queue = $queues[$role] ?? [];
            $empty = $empty && ($queue['state'] ?? null) === 'known' && ($queue['unreadCount'] ?? null) === 0
                && ($queue['pendingCount'] ?? null) === 0 && ($queue['dueCount'] ?? null) === 0;
        }
        $failed = $retried = $maxAttempts = $pending = 0;
        foreach ($snapshot['jobs']['groups'] ?? [] as $group) {
            $count = (int) ($group['count'] ?? 0);
            $failed += in_array($group['status'] ?? null, ['failed', 'cancelled'], true) ? $count : 0;
            $pending += in_array($group['status'] ?? null, ['queued', 'running'], true) ? $count : 0;
            $retried += (int) ($group['retried'] ?? 0);
            $maxAttempts = max($maxAttempts, (int) ($group['max_attempt'] ?? 0));
        }
        $healthy = $empty && $pending === 0 && $failed === 0 && ($snapshot['outbox']['dead'] ?? null) === 0 && ($snapshot['outbox']['pending'] ?? null) === 0 && $maxAttempts <= 4;
        $base = ['remaining' => $pending, 'failed' => $failed, 'lost' => $healthy ? 0 : null, 'retried' => $retried, 'maxAttempts' => $maxAttempts, 'configuredMaximumAttempts' => 4, 'completedAtSeconds' => $elapsed,
            'basis' => 'Exact catalog counts and music metadata identities, completed scan claims, known-empty Redis queues and terminal monitored jobs/outbox.',
            'movieMetadataEnrichment' => 'unexercised: the normal scan and metadata sync do not call the movie enricher'];
        return ['scan' => ['completed' => $scan && $healthy] + $base, 'metadata' => ['completed' => $scan && $metadata && $healthy] + $base];
    }

    /**
     * Polls every five seconds until the scan, and when required the metadata sync, completes. A pass reads
     * the target host's clock from the observer's stream, the database with psql and Redis with redis-cli,
     * and starts no PHP process in the guest. Web's statistics boot a console there, so they are read once,
     * on the completing pass or, if the wait fails before it, once for the failure.
     *
     * @param array<string,mixed> $state
     * @param array{monotonic:float,epochSeconds:float} $marker
     * @return array<string,mixed>
     */
    private function waitMaintenance(array $state, Application $application, Observer $observer, string $directory, array $marker, float $minimumDuration = 0, ?RunningProcess $maintenance = null, bool $requireMetadata = true): array
    {
        $from = gmdate('Y-m-d\TH:i:s', (int) $marker['epochSeconds']) . 'Z';
        $sampler = new DatabaseSampler(array_map(static fn(array $library): string => $library['id'], $state['provision']['libraries']), $from);
        $until = Runtime::now() + $this->configuration['maintenanceDeadlineSeconds'];
        $completed = [];
        $webRead = false;
        try {
            while (Runtime::now() < $until) {
                if ($maintenance !== null && !$this->runtime->alive($maintenance) && ($maintenance->result()->exitCode ?? 1) !== 0) {
                    throw new \RuntimeException('Normal maintenance command failed during playback.');
                }
                if (!$observer->alive()) {
                    throw new \RuntimeException('Host observer exited before workload completion.');
                }
                $roles = $this->roles();
                $clock = $observer->update($roles, 'measured');
                if ($clock['monotonic'] - $marker['monotonic'] > $this->configuration['maintenanceDeadlineSeconds']) {
                    throw new \RuntimeException('Maintenance exceeded its declared target-host deadline.');
                }
                $snapshot = $this->database($sampler);
                $queues = $application->queues();
                $evidence = self::maintenanceEvidence($snapshot, $queues, $clock['monotonic'] - $marker['monotonic']);
                $diagnostics = ['redis' => $this->redisDiagnostics()];
                foreach ($evidence as $role => $completion) {
                    if ($completion['completed']) {
                        $completed[$role] ??= $completion;
                        if ($maintenance === null || !$this->runtime->alive($maintenance)) {
                            $completed[$role]['completedAtEpochSeconds'] ??= $clock['epochSeconds'];
                        }
                    }
                }
                $finished = $evidence['scan']['completed'] && (!$requireMetadata || $evidence['metadata']['completed']) && $clock['monotonic'] - $marker['monotonic'] >= $minimumDuration;
                if ($finished) {
                    $webRead = true;
                    $diagnostics['web'] = $this->webDiagnostics();
                }
                self::recordMaintenance($directory, ['monotonic' => $clock['monotonic'], 'epochSeconds' => $clock['epochSeconds'], 'snapshot' => $snapshot, 'queues' => $queues, 'completion' => $evidence, 'diagnostics' => $diagnostics]);
                if ($finished) {
                    return $completed;
                }
                $this->runtime->pause(5);
            }
            throw new \RuntimeException('Maintenance did not complete within the declared deadline.');
        } catch (\Throwable $error) {
            if (!$webRead) {
                self::recordMaintenance($directory, ['failure' => $error->getMessage(), 'diagnostics' => $this->failureDiagnostics()]);
            }
            throw $error;
        }
    }

    /** @param array<string,mixed> $observation */
    private static function recordMaintenance(string $directory, array $observation): void
    {
        $encoded = json_encode($observation, JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($directory . '/database.jsonl', $encoded, FILE_APPEND | LOCK_EX) !== strlen($encoded)) {
            throw new \RuntimeException('Cannot retain the complete database observation.');
        }
    }

    /** @return array<string,mixed> */
    private function diagnostics(): array
    {
        return ['web' => $this->webDiagnostics(), 'redis' => $this->redisDiagnostics()];
    }

    /**
     * Each diagnostic that answers, and the error of each that does not.
     *
     * @return array<string,mixed>
     */
    private function failureDiagnostics(): array
    {
        $diagnostics = [];
        foreach (['web' => $this->webDiagnostics(...), 'redis' => $this->redisDiagnostics(...)] as $name => $read) {
            try {
                $diagnostics[$name] = $read();
            } catch (\Throwable $error) {
                $diagnostics[$name] = ['error' => $error->getMessage()];
            }
        }
        return $diagnostics;
    }

    /**
     * Web's server statistics: every worker present and none failed. The console command boots the
     * application kernel in web.
     *
     * @return array<string,mixed>
     */
    private function webDiagnostics(): array
    {
        $deployment = $this->deploymentState();
        $home = ApplicationLayout::fromArray($deployment['layout']);
        $arguments = ['exec', '-T', ...HostSampler::harnessLabel('probe'), 'web', 'php', $home->path('bin/console'), 'app:server:stats', '--json', '--no-interaction'];
        for ($attempt = 1; ; ++$attempt) {
            $web = $this->docker->compose($deployment['configuration']['name'], $deployment['composeFile'], $arguments, timeout: 30, check: false);
            $output = substr($web->stdout . $web->stderr, 0, 2048);
            if ($web->exitCode === 0 || $attempt === 3 || !self::unansweredControlRequest($output)) {
                break;
            }
            // Keep every unanswered request as evidence; only the measurement sample is retried.
            $this->webControlRetries[] = ['epochSeconds' => microtime(true), 'output' => $output];
        }
        if ($web->exitCode !== 0) {
            throw new \RuntimeException('Web server statistics failed: ' . trim($output));
        }
        $statistics = json_decode(trim($web->stdout), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($statistics) || ($statistics['missing_workers'] ?? null) !== [] || ($statistics['worker_errors'] ?? null) !== []) {
            throw new \RuntimeException('Web worker or pool diagnostics are incomplete.');
        }
        return $statistics;
    }

    /**
     * Redis's memory, persistence and error statistics; an eviction, an OOM refusal or a failed AOF write
     * is an unexpected exit.
     *
     * @return array<string,string>
     */
    private function redisDiagnostics(): array
    {
        $deployment = $this->deploymentState();
        // The preset's ACL disables `default`; the application user's rules grant INFO. Compose passes the
        // named variable from its own environment, which keeps the password off its argument list.
        $redis = $this->docker->compose(
            $deployment['configuration']['name'],
            $deployment['composeFile'],
            ['exec', '-T', ...HostSampler::harnessLabel('probe'), '--env', 'REDISCLI_AUTH', RedisCredentials::SERVICE, 'redis-cli', '--user', RedisCredentials::USER, '--no-auth-warning',
                '--raw', 'INFO', 'memory', 'persistence', 'stats', 'errorstats'],
            env: ['REDISCLI_AUTH' => $deployment['configuration']['environment']['REDIS_PASSWORD']],
            timeout: 15,
        )->stdout;
        $info = [];
        foreach (explode("\n", $redis) as $line) {
            if (str_contains($line, ':') && !str_starts_with($line, '#')) {
                [$key, $value] = explode(':', trim($line), 2);
                $info[$key] = $value;
            }
        }
        if (($info['maxmemory_policy'] ?? null) !== 'noeviction' || (int) ($info['evicted_keys'] ?? 0) !== 0
            || isset($info['errorstat_OOM']) || ($info['aof_last_write_status'] ?? null) !== 'ok') {
            $this->unexpectedExits[] = 'Redis eviction, persistence or required-write failure observed.';
        }
        return $info;
    }

    /**
     * Statements PostgreSQL compiled with JIT, from pg_stat_statements; an empty list when none was.
     *
     * @return array<string,mixed>
     */
    private function jitStatements(): array
    {
        $deployment = $this->deploymentState();
        $environment = $deployment['configuration']['environment'];
        $sql = <<<'SQL'
            BEGIN READ ONLY;
            SET LOCAL statement_timeout = '10s';
            SELECT coalesce(jsonb_agg(to_jsonb(s) ORDER BY s.jit_functions DESC), '[]'::jsonb) FROM (
                SELECT userid::regrole::text AS role, queryid, toplevel, calls, rows, total_exec_time, jit_functions, jit_generation_time,
                    jit_inlining_count, jit_optimization_count, jit_emission_count, left(query, 2048) AS query
                FROM public.pg_stat_statements WHERE jit_functions > 0 ORDER BY jit_functions DESC LIMIT 100) s;
            COMMIT;
            SQL;
        try {
            $output = $this->docker->compose($deployment['configuration']['name'], $deployment['composeFile'], ['exec', '-T', ...HostSampler::harnessLabel('probe'), 'postgres', 'psql', '-X', '-qAt', '-v', 'ON_ERROR_STOP=1', '-U', $environment['DB_USERNAME'], '-d', $environment['DB_DATABASE']], input: $sql, timeout: 15)->stdout;
            $rows = json_decode(trim($output), true, flags: JSON_THROW_ON_ERROR);
            return is_array($rows) && array_is_list($rows) ? ['statements' => $rows] : ['error' => 'pg_stat_statements returned no statement list.'];
        } catch (\Throwable $error) {
            return ['error' => $error->getMessage()];
        }
    }

    /** @return array<string,mixed> */
    private function database(DatabaseSampler $sampler): array
    {
        $deployment = $this->deploymentState();
        $environment = $deployment['configuration']['environment'];
        $output = $this->docker->compose($deployment['configuration']['name'], $deployment['composeFile'], ['exec', '-T', ...HostSampler::harnessLabel('probe'), 'postgres', 'psql', '-X', '-qAt', '-v', 'ON_ERROR_STOP=1', '-U', $environment['DB_USERNAME'], '-d', $environment['DB_DATABASE']], input: $sampler->sql(), timeout: 15)->stdout;
        return $sampler->parse($output);
    }

    /** @return array<string,int> */
    private function roles(): array
    {
        $deployment = $this->deploymentState();
        $ids = [];
        foreach (['org.baander.preset.owner=' . $deployment['owner'], 'app.baander.worker.namespace=' . $this->configuration['name']] as $label) {
            $output = trim($this->docker->run(['ps', '--all', '--quiet', '--no-trunc', '--filter', 'label=' . $label])->stdout);
            $ids = [...$ids, ...(preg_split('/\s+/', $output, flags: PREG_SPLIT_NO_EMPTY) ?: [])];
        }
        if ($ids === []) {
            return [];
        }
        $roles = Observer::rolesFromInspection(json_decode($this->docker->run(['inspect', ...(array_unique($ids) |> array_values(...))])->stdout, true, flags: JSON_THROW_ON_ERROR), $this->configuration['name'], $deployment['owner']);
        foreach ($this->observedRoles as $role => $pid) {
            if (!isset($this->restartingRoles[$role]) && ($roles[$role] ?? null) !== $pid) {
                $this->unexpectedExits[] = 'Required role exited or changed PID: ' . $role;
            }
        }
        $this->observedRoles = $roles;
        return $roles;
    }

    /** @param array<string,mixed> $state */
    private function observer(array $state, string $directory): Observer
    {
        return new Observer($this->docker, $this->runtime, $directory, $state['images']['app'], ApplicationLayout::fromArray($this->deploymentState()['layout']), $this->configuration['observerMemoryMiB']);
    }

    private function preset(): Preset
    {
        return new Preset(new StateStore($this->directory . '/deployment'), $this->docker, $this->runtime->executor, $this->runtime->environment, $this->runtime->configuration->budgets->seconds('cleanup'));
    }

    /** @return array<string,mixed> */
    private function deploymentState(): array
    {
        return new StateStore($this->directory . '/deployment')->load() ?? throw new \RuntimeException('Preset deployment state is missing.');
    }

    /** @return array<string,mixed> */
    private function dataset(): array
    {
        return AtomicFile::readJson($this->directory . '/dataset-manifest.json');
    }

    /** @return array<string,mixed> */
    private function state(): array
    {
        $state = AtomicFile::readJson($this->statePath());
        if (($state['version'] ?? null) !== 1 || ($state['target'] ?? null) != $this->docker->target->toArray()) {
            throw new \RuntimeException('Qualification state belongs to another Docker target.');
        }
        return $state;
    }

    /** @param array<string,mixed> $state */
    private function save(array $state): void
    {
        AtomicFile::writeJson($this->statePath(), $state);
    }

    private function statePath(): string
    {
        return $this->directory . '/qualification.json';
    }

    /** @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function publicState(array $state): array
    {
        $deployment = $state['effectiveDeployment'] ?? $this->configuration['deployment'];
        return ['version' => 1, 'name' => $this->configuration['name'], 'phase' => $state['phase'], 'capability' => $deployment['capability'], 'size' => $deployment['size'],
            'stateDirectory' => $this->directory, 'datasetDigest' => $state['datasetDigest'] ?? null, 'runs' => $state['runs'], 'qualificationClaim' => false];
    }
}
