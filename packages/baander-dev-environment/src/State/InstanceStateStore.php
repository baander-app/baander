<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\State;

use Baander\Containers\Resources\ResourceLedger;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\FileLock;
use Baander\Filesystem\Paths;
use Baander\Filesystem\PrivateDirectory;

final class InstanceStateStore
{
    public readonly string $root;

    public function __construct(string $root)
    {
        $this->root = Paths::absolutePath($root);
        $this->guard(fn() => PrivateDirectory::assertNoSymlinks($this->root));
    }

    public function scope(): string
    {
        return substr(hash('xxh128', $this->root), 0, 12);
    }

    /** The Compose project of an instance. Every volume named for it starts with this name. */
    public function project(string $instanceId): string
    {
        return 'baander-' . $instanceId . '-' . $this->scope();
    }

    /** @param array<string,string>|null $environment */
    public static function default(?array $environment = null): self
    {
        $environment ??= getenv();
        $stateHome = ($environment['XDG_STATE_HOME'] ?? '') !== '' ? $environment['XDG_STATE_HOME'] : (($environment['HOME'] ?? '') . '/.local/state');
        return new self($stateHome . '/baander/development');
    }

    public function directory(string $instanceId): string
    {
        if (preg_match('/\A(?:persistent|preview-[0-9a-f]{16})\z/', $instanceId) !== 1) {
            throw new WorkflowError('Invalid development instance identifier.');
        }
        $directory = $this->root . '/' . $instanceId;
        $this->guard(fn() => PrivateDirectory::assertNoSymlinks($directory));
        return $directory;
    }

    private function prepare(string $instanceId): string
    {
        $directory = $this->directory($instanceId);
        $this->guard(fn() => PrivateDirectory::prepare($directory));
        return $directory;
    }

    /** @return array<string,mixed>|null */
    public function load(string $instanceId): ?array
    {
        $path = $this->directory($instanceId) . '/state.json';
        $this->guard(fn() => PrivateDirectory::assertNoSymlinks($path));
        if (!file_exists($path)) {
            return null;
        }
        $value = $this->guard(fn() => AtomicFile::readJson($path));
        if (($value['id'] ?? null) !== $instanceId) {
            throw new WorkflowError('Instance identity does not match; preserve saved state for recovery.');
        }
        return $value;
    }

    /** @param array<string,mixed> $record */
    public function save(string $instanceId, array $record): void
    {
        if (($record['id'] ?? null) !== $instanceId) {
            throw new WorkflowError('Instance record identity does not match its destination.');
        }
        RetainedState::assertVersion($record);
        $existing = $this->load($instanceId);
        if ($existing !== null) {
            RetainedState::assertVersion($existing);
            if (isset($existing['version']) && ($record['version'] ?? null) !== $existing['version']) {
                throw new WorkflowError('Refusing to downgrade saved instance schema.');
            }
        }
        $path = $this->prepare($instanceId) . '/state.json';
        $this->guard(function () use ($path, $record): void {
            $template = null;
            if (file_exists($path)) {
                PrivateDirectory::assertNoSymlinks($path);
                $content = file_get_contents($path);
                if ($content === false) {
                    throw new WorkflowError('Cannot read saved instance; preserve it for recovery.');
                }
                try {
                    $template = json_decode($content, flags: JSON_THROW_ON_ERROR);
                } catch (\JsonException $error) {
                    throw new WorkflowError('Cannot read saved instance; preserve it for recovery.', previous: $error);
                }
            }
            AtomicFile::writeJson($path, $this->preserveObjects($record, $template));
        });
    }

    /** @param array<array-key,mixed> $value
     * @return array<array-key,mixed>
     */
    private function preserveObjects(array $value, mixed $template): array
    {
        $maps = [
            'environment',
            'migration_hashes',
            'image_pins',
            'state_mounts',
            'volumes',
            'adoption_inventory',
            'containers',
            'extensions',
        ];
        foreach ($value as $key => $item) {
            if (!is_array($item)) {
                continue;
            }
            $previous = $template instanceof \stdClass ? ($template->{$key} ?? null)
                : (is_array($template) ? ($template[$key] ?? null) : null);
            if ($item === [] && ($previous instanceof \stdClass || in_array($key, $maps, true))) {
                $value[$key] = new \stdClass();
            } else {
                $value[$key] = $this->preserveObjects($item, $previous);
            }
        }
        return $value;
    }

    public function setEnabled(string $instanceId, bool $enabled): void
    {
        $this->guard(fn() => AtomicFile::writeJson($this->prepare($instanceId) . '/intent.json', ['enabled' => $enabled]));
    }

    public function enabled(string $instanceId): bool
    {
        $path = $this->directory($instanceId) . '/intent.json';
        $this->guard(fn() => PrivateDirectory::assertNoSymlinks($path));
        if (!file_exists($path)) {
            return false;
        }
        $value = $this->guard(fn() => AtomicFile::readJson($path));
        if (!is_bool($value['enabled'] ?? null)) {
            throw new WorkflowError('Invalid updater intent; inspect saved state before continuing.');
        }
        return $value['enabled'];
    }

    public function lock(string $instanceId, bool $blocking = true): FileLock
    {
        return $this->guard(fn() => FileLock::acquire($this->prepare($instanceId) . '/operation.lock', !$blocking));
    }

    /**
     * Null while another operation holds the instance.
     *
     * @phpstan-impure
     */
    public function tryLock(string $instanceId): ?FileLock
    {
        return $this->guard(fn(): ?FileLock => FileLock::tryAcquire($this->prepare($instanceId) . '/operation.lock'));
    }

    /**
     * Who works on the instance: the process that took the operation lock, or the release's code that
     * does a step under it, with the step. Null while nobody does.
     *
     * @return array<string,int|string|null>|null
     */
    public function operation(string $instanceId): ?array
    {
        $lock = $this->tryLock($instanceId);
        if ($lock !== null) {
            $lock->release();
            return null;
        }
        $handover = $this->load($instanceId)['handover'] ?? null;
        return isset($handover['accepted'])
            ? ['process' => $handover['accepted']['process'], 'since' => $handover['accepted']['at'], 'step' => $handover['step'], 'revision' => $handover['revision']]
            : ['process' => FileLock::holder($this->directory($instanceId) . '/operation.lock')];
    }

    /**
     * Resource receipts under an instance directory are settled by their own ledger, which
     * removes what it tracks and then the receipt. A receipt the ledger cannot settle keeps
     * its directory.
     *
     * @param array<string,string> $environment
     * @param bool $workers whether the receipts of the worker boots are settled too, which removes their volumes
     */
    public function recoverReceipts(string $instanceId, array $environment, float $seconds, bool $workers = true): void
    {
        $directory = $this->directory($instanceId);
        $receipts = self::receipts($directory);
        if (!$workers) {
            $receipts = array_filter($receipts, static fn(string $receipt): bool => !str_starts_with($receipt, $directory . '/workers/')) |> array_values(...);
        }
        $this->guard(static fn() => ResourceLedger::recoverInterrupted($receipts, $environment, $seconds));
    }

    /** Deletes everything saved for an instance, so it no longer resolves for any command. */
    public function remove(string $instanceId): void
    {
        $directory = $this->directory($instanceId);
        $receipt = self::receipts($directory)[0] ?? null;
        if ($receipt !== null) {
            throw new WorkflowError('Recover unresolved resources before removing this instance: ' . $receipt);
        }
        if (!file_exists($directory) && !is_link($directory)) {
            return;
        }
        $this->guard(fn() => self::delete($directory));
    }

    /** Deletes the source tree of a release with its record and its build logs. */
    public function removeBuild(string $instanceId, string $id): void
    {
        $builds = $this->directory($instanceId) . '/builds';
        $retired = $builds . '/.retired-' . $id;
        // Out of the way at once: a deletion that is cut short leaves no half tree under the old name.
        if (is_dir($builds . '/' . $id) && !rename($builds . '/' . $id, $retired)) {
            throw new WorkflowError('Cannot retire the source of a former release: ' . $builds . '/' . $id);
        }
        foreach ([...(glob($builds . '/.retired-*', GLOB_ONLYDIR) ?: []), ...(glob($builds . '/' . $id . '-*.log') ?: []), $builds . '/' . $id . '.json'] as $path) {
            $this->guard(fn() => self::delete($path));
        }
    }

    /** @return list<string> */
    private static function receipts(string $directory): array
    {
        if (!is_dir($directory) || is_link($directory)) {
            return [];
        }
        $receipts = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        // A worker boot or a checkpoint keeps its receipts in its own directory. Deeper are only
        // the source trees of the builds, with millions of files in a long-lived instance.
        $files->setMaxDepth(2);
        foreach ($files as $file) {
            if ($file->getExtension() === 'json' && ResourceLedger::isReceipt($file->getPathname())) {
                $receipts[] = $file->getPathname();
            }
        }
        sort($receipts);
        return $receipts;
    }

    /** Unlinks symlinks without following them; no saved entry points outside the state root. */
    private static function delete(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            if (!chmod($path, 0700)) {
                throw new \RuntimeException('Cannot open instance state directory for removal: ' . $path);
            }
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                self::delete($path . '/' . $entry);
            }
            if (!rmdir($path)) {
                throw new \RuntimeException('Cannot remove instance state directory: ' . $path);
            }
        } elseif ((file_exists($path) || is_link($path)) && !unlink($path)) {
            throw new \RuntimeException('Cannot remove instance state: ' . $path);
        }
    }

    /** @return array<string,mixed> */
    public function resolveInstance(string $worktree, string $repository, ?string $selected = null): array
    {
        $identity = $selected ?? ProcessEnvironment::previewId($worktree, $repository);
        $record = $this->load($identity);
        if ($record === null) {
            throw new WorkflowError('No configured instance. Run make ' . ($identity === 'persistent' ? 'dev-up' : 'preview-up') . ' first.');
        }
        if (($record['repository'] ?? $repository) !== $repository) {
            throw new WorkflowError('The saved instance belongs to another repository.');
        }
        return $record;
    }

    /** @template T
     * @param callable():T $operation
     * @return T
     */
    private function guard(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (\RuntimeException $error) {
            throw new WorkflowError($error->getMessage(), previous: $error);
        }
    }
}
