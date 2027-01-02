<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Release;

use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Resources\ResourceKind;
use Baander\Containers\Resources\ResourceLedger;
use Baander\DevEnvironment\Configuration\MediaMounts;
use Baander\DevEnvironment\Host\CapturedConnections;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Runtime\ComposeRuntime;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\State\ReleaseContract;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Build\BuildRequest;
use Baander\Images\Build\Source;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\ProcessSpec;

class ReleaseBuilder
{
    /** The configured image of each service beside the application. */
    private const array SERVICES = ['postgres_image' => 'postgres', 'pooler_image' => 'postgres', 'nginx_image' => 'nginx', 'redis_image' => 'developmentRedis'];

    private readonly CapturedConnections $connections;

    public function __construct(private readonly ?InstanceStateStore $store, private readonly CommandExecutor $runner, private readonly ToolingConfiguration $configuration, ?CapturedConnections $connections = null)
    {
        $this->connections = $connections ?? new CapturedConnections($runner, ProcessEnvironment::clean());
    }

    /**
     * Writes the source tree of the next release below the instance's state.
     *
     * @param array<string,mixed> $instance
     * @return array{revision:string,source:string}
     */
    public function checkout(array $instance): array
    {
        $directory = $this->store?->directory($instance['id']) ?? throw new WorkflowError('Release preparation requires an instance state store.');
        PrivateDirectory::prepare($directory . '/builds');
        $source = $directory . '/builds/' . bin2hex(random_bytes(16));
        if ($instance['kind'] === 'persistent') {
            [, $revision] = Source::checkoutRevision($this->runner, $instance['repository'], $directory . '/managed', $source);
        } else {
            $revision = Source::snapshotWorktree($this->runner, $instance['worktree'], $source);
        }
        return ['revision' => $revision, 'source' => $source];
    }

    /**
     * @param array<string,mixed> $instance
     * @param array{revision:string,source:string}|null $checkout the source to build, when another controller wrote it
     * @return array<string,mixed>
     */
    public function prepare(array &$instance, ?array $checkout = null): array
    {
        if ($this->store === null) {
            throw new WorkflowError('Release preparation requires an instance state store.');
        }
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        ['revision' => $revision, 'source' => $source] = $checkout ?? $this->checkout($instance);
        $layout = ApplicationLayout::load($source . '/packages/baander-configuration/resources/application-layout.json');
        $media = new MediaMounts($layout)->preflight($instance['media'] ?? [], $this->store->root, new ComposeRuntime($this->store, $this->runner)->environment($instance), array_column(array_diff_key($instance['state_mounts'] ?? [], ['media' => true]), 'target'));
        $instance['media'] = $media;
        $instance['target_revision'] = $revision;
        $this->store->save($instance['id'], $instance);
        $release = ['revision' => $revision, 'source' => $source, 'layout' => $layout->toArray()];
        $targets = self::targets($instance['kind']);
        $release['tool_image'] = $this->build($docker, $source, $targets['tool_image'], $revision);
        $this->frontend($docker, $source, $release['tool_image']);
        foreach (['app_image', 'worker_image', 'operator_image'] as $key) {
            $release[$key] = $this->build($docker, $source, $targets[$key], $revision);
        }
        // The database image also runs the pooler. Data keeps its retained PostgreSQL image;
        // the pooler always runs from this release's build. Both roles share one export:
        // every docker build export receives a fresh attestation index digest, so a second
        // build of the shared tag would orphan the identity recorded for the first role.
        $databaseImageId = null;
        foreach (self::SERVICES as $key => $role) {
            $selection = $this->configuration->images->role($role);
            $retained = in_array($key, ['postgres_image', 'redis_image'], true) ? ($instance[$key] ?? $instance['release']['images'][$key]['resolvedId'] ?? null) : null;
            // A retained image can leave the daemon while its instance is stopped, because no
            // container holds it then; keep it only while the daemon still resolves it and
            // otherwise continue the data on this release's image.
            if ($retained !== null && !$docker->holdsImage($retained)) {
                $retained = null;
            }
            if ($retained !== null) {
                $release[$key] = $retained;
            } elseif ($role === 'postgres') {
                $release[$key] = $databaseImageId ??= $this->service($docker, $source, $key, $revision);
            } else {
                $release[$key] = $this->service($docker, $source, $key, $revision);
            }
            $release['image_selections'][$key] = [...$selection->toArray(), 'id' => $release[$key], 'retained' => $retained !== null];
        }
        $release['image_pins'] = [];
        foreach ($release as $key => $image) {
            if (str_ends_with($key, '_image')) {
                $release['image_pins'][$key] = $this->pin($docker, $instance, $source, $key, $image);
            }
        }
        return ReleaseContract::prepared($release, $instance, $this->configuration, $this->store)->toArray();
    }

    /**
     * Builds images of a prepared release again that left the daemon, from its saved source, which
     * stays as it is, and returns the release with them.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     * @param list<string> $missing the keys of the images
     * @return array<string,mixed>
     */
    public function rebuild(array $instance, array $release, array $missing): array
    {
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        ['source' => $source, 'revision' => $revision] = $release;
        $targets = self::targets($instance['kind']);
        $built = [];
        foreach ($missing as $key) {
            // The data and the pooler share one build, as in prepare().
            $image = $built[$targets[$key] ?? self::SERVICES[$key]] ??= isset($targets[$key])
                ? $this->build($docker, $source, $targets[$key], $revision)
                : $this->service($docker, $source, $key, $revision);
            $release['images'][$key]['resolvedId'] = $image;
            $release['image_pins'][$key] = $this->pin($docker, $instance, $source, $key, $image);
            if (isset($release['effective'][$key])) {
                $release['effective'][$key] = $image;
            }
        }
        return ReleaseContract::fromArray($release)->toArray();
    }

    /** @return array<string,string> the build target of each image that has the application's code */
    private static function targets(string $kind): array
    {
        return ['tool_image' => 'dev-tools', 'app_image' => $kind === 'persistent' ? 'production' : 'dev-runtime', 'worker_image' => 'worker', 'operator_image' => 'dev-operator'];
    }

    /** The image of a service beside the application, built from the source or pulled as the configuration selects it. */
    private function service(Client $docker, string $source, string $key, string $revision): string
    {
        $role = self::SERVICES[$key];
        $log = dirname($source) . '/' . basename($source);
        if ($role === 'postgres' && $this->configuration->provenance['images.postgres.reference'] === 'defaults') {
            $tag = 'baander-development-postgres:' . $revision . '-' . basename($source);
            $docker->run(['build', '--file', $source . '/docker/postgres/Dockerfile', '--tag', $tag, $source . '/docker'], timeout: null, logPath: $log . '-postgres.log');
            return $this->imageId($docker, $tag);
        }
        $selection = $this->configuration->images->role($role);
        if (!$selection->isPinned() || !$docker->holdsImage($selection->reference)) {
            $docker->run(['pull', $selection->reference], timeout: 300, logPath: $log . '-' . $key . '.log');
        }
        return $this->imageId($docker, $selection->reference);
    }

    /** @param array<string,mixed> $instance */
    private function pin(Client $docker, array $instance, string $source, string $key, string $image): string
    {
        $pin = 'baander-development-release-' . substr($key, 0, -6) . ':' . $instance['project'] . '-' . basename($source);
        $docker->run(['image', 'tag', $image, $pin]);
        return $pin;
    }

    public function imageId(Client $docker, string $name): string
    {
        return trim($docker->run(['image', 'inspect', '--format', '{{.Id}}', $name])->stdout);
    }

    public function build(Client $docker, string $source, string $target, string $revision): string
    {
        $tag = 'baander-development-' . $target . ':' . $revision . '-' . basename($source);
        $request = BuildRequest::fromSource($source, $target, $revision, $tag, $this->configuration->images->role('operatorHelper'), $this->configuration->images->role('ffmpeg'));
        $docker->run($request->arguments, timeout: null, logPath: dirname($source) . '/' . basename($source) . '-' . $target . '.log');
        return $request->imageId($docker->run(['image', 'inspect', $tag])->stdout);
    }

    public function frontend(Client $docker, string $source, string $image): void
    {
        $name = 'baander-assets-' . bin2hex(random_bytes(6));
        $ledger = new ResourceLedger(
            dirname($source) . '/' . basename($source) . '-frontend-resources.json',
            $docker,
            $this->connections->environment(),
        );
        $ledger->scoped(function () use ($ledger, $docker, $source, $image, $name): void {
            $ledger->create(ResourceKind::Container, $name, [
                '--workdir', '/work/ui/web', $image,
                'sh', '-ec', 'yarn install --immutable && yarn build',
            ]);
            $docker->run(['cp', $source . '/.', $name . ':/work'], timeout: 300);
            $docker->run(['start', '--attach', $name], timeout: null, logPath: dirname($source) . '/' . basename($source) . '-frontend.log');
            if (trim($docker->run(['inspect', '--format', '{{.State.ExitCode}}', $name])->stdout) !== '0') {
                throw new WorkflowError('Frontend build failed before activation.');
            }
            $docker->run(['cp', $name . ':/work/public/.', $source . '/public'], timeout: 300);
        }, $this->configuration->budgets->seconds('cleanup'));
    }
}
