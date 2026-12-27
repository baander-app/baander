<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentUnit;
use Baander\Core\MediaFolders;
use Baander\Core\PhpRole;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** External-controller proof: successful immutable-ID removal, never stopped-state observation. */
#[Exclude]
final readonly class DockerWorkerContainment
{
    private const string INSPECT_FORMAT = <<<'FORMAT'
    {"id":{{json .Id}},"namespace":{{json (index .Config.Labels "app.baander.worker.namespace")}},"bootId":{{json (index .Config.Labels "app.baander.worker.boot-id")}},"role":{{json (index .Config.Labels "app.baander.worker.role")}},"privileged":{{json .HostConfig.Privileged}},"pidMode":{{json .HostConfig.PidMode}},"cgroupnsMode":{{json .HostConfig.CgroupnsMode}},"mounts":{{json .Mounts}},"mountRequests":{{json (index .HostConfig "Mounts")}},"binds":{{json (index .HostConfig "Binds")}},"tmpfs":{{json (index .HostConfig "Tmpfs")}},"devices":{{json (index .HostConfig "Devices")}},"deviceRequests":{{json (index .HostConfig "DeviceRequests")}},"groupAdd":{{json (index .HostConfig "GroupAdd")}},"capAdd":{{json (index .HostConfig "CapAdd")}},"capDrop":{{json .HostConfig.CapDrop}},"securityOpt":{{json .HostConfig.SecurityOpt}},"memory":{{json .HostConfig.Memory}},"memorySwap":{{json .HostConfig.MemorySwap}},"nanoCpus":{{json .HostConfig.NanoCpus}},"cpuQuota":{{json .HostConfig.CpuQuota}},"cpuShares":{{json .HostConfig.CpuShares}},"pidsLimit":{{json .HostConfig.PidsLimit}},"cpuSet":{{json .HostConfig.CpusetCpus}},"oomScoreAdj":{{json .HostConfig.OomScoreAdj}},"restart":{{json .HostConfig.RestartPolicy.Name}},"retryCount":{{json .HostConfig.RestartPolicy.MaximumRetryCount}}}
    FORMAT;

    /**
     * The per-boot IPC store admission: the deployment lifecycle creates the volume with exactly
     * these local-driver options, a shared tmpfs capped at 16 MB, so the store never reaches the disk.
     */
    private const array IPC_VOLUME_OPTIONS = ['type' => 'tmpfs', 'device' => 'tmpfs', 'o' => 'size=16m'];

    /** @param Closure(list<string>): string $execute Successful commands return stdout; every command failure throws. */
    public function __construct(private Closure $execute, private ?DeploymentContainerRecipe $recipe = null)
    {
    }

    /**
     * Only private PID/cgroup namespaces, admitted media and IPC mounts, the admitted
     * execution unit's hardware encoder device and group and no other device,
     * all capabilities dropped, and no-new-privileges are accepted.
     * The trusted controller creates one container per unit and fresh boot and
     * records its immutable ID and labels before starting it. These labels do not
     * defend against a malicious Docker operator; durable boot-to-ID inventory is
     * the caller's responsibility. Removal itself supplies proof for that known ID.
     */
    public function retire(string $containerId, DeploymentLease $lease, DeploymentUnit $unit): void
    {
        $this->verifyIsolation($containerId, $lease->namespace, $lease->bootId, $unit, retirement: true);
        $this->checkpointLogs($containerId);
        $removed = ($this->execute)(['container', 'rm', '--force', $containerId]);
        if (trim($removed) !== $containerId) {
            throw new RuntimeException('Immutable container removal was not confirmed.');
        }
    }

    /**
     * Trusted recovery callers must first read durable retirement intent recording
     * verified isolation for this exact namespace, boot and immutable container ID.
     * The executor must be pinned to that intent's Docker daemon. Only then can a
     * successful empty listing reconcile a prior removal; absence alone is not
     * ordinary containment proof. A remaining container must still pass isolation.
     */
    public function reconcileRemoval(string $containerId, string $namespace, string $bootId, DeploymentUnit $unit): void
    {
        DeploymentLease::validateIdentity($namespace, $bootId);
        if (preg_match('/\A[0-9a-f]{64}\z/D', $containerId) !== 1) {
            throw new InvalidArgumentException('Containment requires a full immutable lowercase 64-hex container ID.');
        }
        $listed = ($this->execute)([
            'container', 'ls', '--all', '--no-trunc', '--filter', 'id=' . $containerId, '--format', '{{.ID}}',
        ]);
        if (trim($listed) === '') {
            return;
        }
        if (trim($listed) !== $containerId) {
            throw new RuntimeException('Container listing did not confirm the exact immutable ID.');
        }
        $this->verifyIsolation($containerId, $namespace, $bootId, $unit, retirement: true);
        $this->checkpointLogs($containerId);
        $removed = ($this->execute)(['container', 'rm', '--force', $containerId]);
        if (trim($removed) !== $containerId) {
            throw new RuntimeException('Immutable container removal was not confirmed.');
        }
    }

    /** A bounded checkpoint follows stop, while the immutable container still owns its stream. */
    private function checkpointLogs(string $containerId): void
    {
        if ($this->recipe?->logVolume === null) {
            return;
        }
        try {
            ($this->execute)(['container', 'stop', '--time', '5', $containerId]);
            $agent = trim(($this->execute)([
                'container', 'ls', '--no-trunc', '--filter', 'label=io.baander.log-agent=true',
                '--filter', 'label=io.baander.log-namespace=' . $this->recipe->namespace, '--format', '{{.ID}}',
            ]));
            if (preg_match('/\A[0-9a-f]{64}\z/D', $agent) !== 1) {
                throw new RuntimeException('No unique collection agent is running.');
            }
            ($this->execute)(['container', 'exec', $agent, 'php', ...PhpRole::LogAgent->arguments(), $this->recipe->appHome . '/bin/log-agent.php', '--checkpoint', $containerId, '--timeout=5']);
        } catch (\Throwable) {
            $directory = $this->recipe->logDirectory();
            if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
                throw new RuntimeException('Cannot retain the failed final log collection checkpoint.');
            }
            $gap = json_encode(['timestamp' => gmdate('c'), 'level' => 'warning', 'message' => 'Final container log collection checkpoint was not confirmed.', 'containerId' => $containerId, 'coverage' => 'gap'], JSON_THROW_ON_ERROR) . "\n";
            if (@file_put_contents($directory . '/collection-gaps.jsonl', $gap, FILE_APPEND | LOCK_EX) !== strlen($gap)) {
                throw new RuntimeException('Cannot retain the failed final log collection checkpoint.');
            }
        }
    }

    public function verifyAdmission(string $containerId, string $namespace, string $bootId, DeploymentUnit $unit): void
    {
        foreach ($this->recipe->mediaMounts ?? [] as $mount) {
            if (isset($mount['source'])) {
                DeploymentContainerRecipe::verifySourceDirectory($mount['source']);
            }
        }
        $this->verifyIsolation($containerId, $namespace, $bootId, $unit);
    }

    /** Inspection verifies identity and isolation only; it supplies no retirement or start receipt. */
    public function verifyIsolation(string $containerId, string $namespace, string $bootId, DeploymentUnit $unit, bool $retirement = false): void
    {
        DeploymentLease::validateIdentity($namespace, $bootId);
        if (preg_match('/\A[0-9a-f]{64}\z/D', $containerId) !== 1) {
            throw new InvalidArgumentException('Containment requires a full immutable lowercase 64-hex container ID.');
        }
        $raw = ($this->execute)(['container', 'inspect', '--format', self::INSPECT_FORMAT, $containerId]);
        try {
            $inspection = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new RuntimeException('Container inspection is not valid containment evidence.', 0, $error);
        }
        if (!is_array($inspection) || count($inspection) !== 27
            || ($inspection['id'] ?? null) !== $containerId
            || ($inspection['namespace'] ?? null) !== $namespace
            || ($inspection['bootId'] ?? null) !== $bootId
            || ($inspection['role'] ?? null) !== $unit->value
            || ($inspection['restart'] ?? null) !== 'no' || ($inspection['retryCount'] ?? null) !== 0
            || ($inspection['privileged'] ?? null) !== false
            // Docker's empty PidMode denotes its own private PID namespace.
            || ($inspection['pidMode'] ?? null) !== ''
            || ($inspection['cgroupnsMode'] ?? null) !== 'private'
            || ($inspection['capDrop'] ?? null) !== ['ALL']
            || !in_array($inspection['securityOpt'] ?? null, [['no-new-privileges'], ['no-new-privileges:true']], true)
        ) {
            throw new RuntimeException('Container identity or isolation policy does not match containment requirements.');
        }
        if ($this->recipe !== null && ($this->recipe->unit !== $unit || !$this->recipe->matchesResources($inspection))) {
            throw new RuntimeException('Container resource limits or out-of-memory score differ from the admitted unit.');
        }
        if (!array_key_exists('mounts', $inspection) || !array_key_exists('mountRequests', $inspection)) {
            throw new RuntimeException('Container inspection does not identify its mounts.');
        }
        $this->verifyMounts($inspection['mounts'], $retirement);
        if (!$retirement) {
            // A container refused for this must still be removable.
            $this->verifyRecursiveReadOnly($inspection['mountRequests']);
        }
        foreach (['binds', 'tmpfs', 'capAdd'] as $field) {
            if (!array_key_exists($field, $inspection) || !in_array($inspection[$field], [null, []], true)) {
                throw new RuntimeException('Container resources do not match containment requirements.');
            }
        }
        $deviceless = array_all(['devices', 'groupAdd', 'deviceRequests'],
            static fn (string $field): bool => array_key_exists($field, $inspection) && in_array($inspection[$field], [null, []], true));
        if (!($this->recipe?->matchesDevices($inspection) ?? $deviceless)) {
            throw new RuntimeException('Container devices, groups or GPU requests differ from the admitted unit.');
        }
    }

    private function verifyMounts(mixed $mounts, bool $retirement = false): void
    {
        $expected = $this->recipe->mediaMounts ?? [];
        if ($this->recipe?->logVolume !== null) {
            $expected[] = ['volume' => $this->recipe->logVolume, 'target' => '/var/log/baander', 'readOnly' => false, 'role' => 'logs'];
        }
        if ($this->recipe?->kernelCacheVolume !== null) {
            $expected[] = ['volume' => $this->recipe->kernelCacheVolume, 'target' => $this->recipe->kernelCacheDirectory(), 'readOnly' => false, 'role' => 'kernel-cache'];
        }
        if ($this->recipe !== null) {
            $expected[] = ['volume' => $this->recipe->ipcVolume, 'target' => '/run/baander-worker', 'readOnly' => false, 'role' => 'ipc'];
        }
        if ($expected === [] && in_array($mounts, [null, []], true)) {
            return;
        }
        if (!is_array($mounts) || !array_is_list($mounts) || count($mounts) !== count($expected)) {
            throw new RuntimeException('Container mounts do not match the admitted media topology.');
        }
        $byTarget = [];
        foreach ($mounts as $mount) {
            if (!is_array($mount) || !is_string($mount['Destination'] ?? null)
                || isset($byTarget[$mount['Destination']])) {
                throw new RuntimeException('Container media mounts require unique destinations.');
            }
            $byTarget[$mount['Destination']] = $mount;
        }
        foreach ($expected as $declaration) {
            $actual = $byTarget[$declaration['target']] ?? [];
            if (isset($declaration['source'])) {
                if (($actual['Type'] ?? null) !== 'bind' || ($actual['Source'] ?? null) !== $declaration['source']
                    || ($actual['RW'] ?? null) !== false || ($actual['Propagation'] ?? null) !== 'rprivate') {
                    throw new RuntimeException('Source bind identity or access differs from admission.');
                }
                continue;
            }
            if (($actual['Type'] ?? null) !== 'volume' || ($actual['Name'] ?? null) !== $declaration['volume']
                || ($actual['Driver'] ?? null) !== 'local' || ($actual['RW'] ?? null) !== !$declaration['readOnly']) {
                throw new RuntimeException('Container media volume identity or access mode differs from admission.');
            }
            $format = '{"name":{{json .Name}},"driver":{{json .Driver}},"options":{{json .Options}},"scope":{{json .Scope}},"mountpoint":{{json .Mountpoint}}}';
            try {
                $volume = json_decode(($this->execute)(['volume', 'inspect', '--format', $format, $declaration['volume']]), true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                throw new RuntimeException('Media volume inspection is not valid admission evidence.', 0, $error);
            }
            if (!is_array($volume) || ($volume['name'] ?? null) !== $declaration['volume']
                || ($volume['driver'] ?? null) !== 'local' || ($volume['scope'] ?? null) !== 'local'
                || !array_key_exists('options', $volume) || !is_string($volume['mountpoint'] ?? null) || !str_starts_with($volume['mountpoint'], '/')
                || ($actual['Source'] ?? null) !== $volume['mountpoint']) {
                throw new RuntimeException('Media storage requires the admitted local volume without driver options.');
            }
            // Docker serializes driver options as a Go map, so {{json .Options}} reports
            // the keys sorted; the pair set is compared order-independently.
            $options = self::canonicalOptions($volume['options']);
            if ($declaration['role'] === 'ipc') {
                // Admission requires the tmpfs-backed store the lifecycle creates (16 MB cap, never
                // on the disk). Retirement also accepts the legacy plain local store: boots created
                // before the tmpfs switch must stay retirable by the fixed operator.
                if ($options !== self::canonicalOptions(self::IPC_VOLUME_OPTIONS) && !($retirement && in_array($options, [null, []], true))) {
                    throw new RuntimeException('The worker IPC store requires its admitted tmpfs-backed local volume.');
                }
                continue;
            }
            if (!in_array($options, [null, []], true)) {
                throw new RuntimeException('Media storage requires the admitted local volume without driver options.');
            }
        }
    }

    private function verifyRecursiveReadOnly(mixed $requests): void
    {
        foreach ($this->recipe->mediaMounts ?? [] as $mount) {
            if (isset($mount['source']) && !MediaFolders::mountedReadOnly($mount['source'], $mount['target'], $requests)) {
                throw new RuntimeException('Source bind is not read-only for the file systems mounted inside it.');
            }
        }
    }

    /** Driver-option key order carries no meaning; both sides compare in sorted-key form. */
    private static function canonicalOptions(mixed $options): mixed
    {
        if (is_array($options)) {
            ksort($options);
        }
        return $options;
    }
}
