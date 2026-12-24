<?php

declare(strict_types=1);

namespace Baander\DevCi\Backend;

use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\Images\ImageCatalog;
use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\Containers\Docker\TargetResolver;
use Baander\Containers\Resources\ImageLedger;
use Baander\Containers\Resources\ResourceKind;
use Baander\Containers\Resources\ResourceLedger;
use Baander\Images\Build\ApplicationImage;
use Baander\Images\Build\BuildOptions;
use Baander\Images\Build\Source;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use RuntimeException;

final class StaticCheck
{
    /**
     * docker exec starts a command under umask 0000 (runc), while docker run, as CI uses it,
     * applies 0022. Prefixed to a command, this gives it CI's umask.
     */
    public const array UMASK = ['sh', '-c', 'umask 022 && exec "$@"', 'sh'];
    private const string OWNER_LABEL = 'org.baander.tooling.run';
    private const string USAGE = <<<'TEXT'
        Usage: check-backend-container.php [--image IMAGE] [--docker-context CONTEXT] [--keep-image DIRECTORY]
                   [--command COMMAND]... [-- COMMAND [ARG ...]]
               check-backend-container.php --remove-image DIRECTORY

        Runs every --command, a shell command line, and then the command after --, in order in one
        disposable container, and stops at the first failure with its status. Without --image, the
        CI image is built from the worktree snapshot and removed afterwards. --keep-image keeps it
        in DIRECTORY, writes its name to DIRECTORY/image and reuses it for an unchanged snapshot;
        --remove-image removes it and DIRECTORY.

        TEXT;

    public static function validateDependencies(string $root): void
    {
        if (!self::installedMatchesLock($root, developmentRequired: true)) {
            throw new RuntimeException('Composer dependencies do not match composer.lock; run composer install with development dependencies first.');
        }
    }

    public static function validateTooling(string $root): void
    {
        if (!self::installedMatchesLock($root . '/scripts', developmentRequired: false)) {
            throw new RuntimeException('Workflow tooling does not match scripts/composer.lock; run composer --working-dir=scripts install first.');
        }
    }

    /** An install made with --no-dev passes only where development packages are optional. */
    private static function installedMatchesLock(string $project, bool $developmentRequired): bool
    {
        try {
            $lock = self::readJson($project . '/composer.lock');
            $installed = self::readJson($project . '/vendor/composer/installed.json');
            if (!isset($lock['packages'], $lock['packages-dev'], $installed['packages'])
                || !is_array($lock['packages']) || !is_array($lock['packages-dev']) || !is_array($installed['packages'])) {
                return false;
            }
            $development = $developmentRequired || ($installed['dev'] ?? true) !== false ? $lock['packages-dev'] : [];
            return self::inventory([...$lock['packages'], ...$development]) === self::inventory($installed['packages']);
        } catch (\JsonException|RuntimeException) {
            return false;
        }
    }

    /** @return array<string,mixed> */
    private static function readJson(string $path): array
    {
        $contents = is_file($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            throw new RuntimeException('Cannot read Composer metadata.');
        }
        $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid Composer metadata.');
        }
        return $decoded;
    }

    /** @param array<mixed> $packages
     * @return array<string,array{string,?string,?string}>
     */
    private static function inventory(array $packages): array
    {
        $inventory = [];
        foreach ($packages as $package) {
            if (!is_array($package) || !is_string($package['name'] ?? null) || !is_string($package['version'] ?? null)) {
                throw new RuntimeException('Invalid Composer package metadata.');
            }
            $references = [];
            foreach (['source', 'dist'] as $kind) {
                $section = $package[$kind] ?? [];
                if (!is_array($section) || (!is_null($section['reference'] ?? null) && !is_string($section['reference']))) {
                    throw new RuntimeException('Invalid Composer reference metadata.');
                }
                $references[] = $section['reference'] ?? null;
            }
            $inventory[$package['name']] = [$package['version'], $references[0], $references[1]];
        }
        ksort($inventory, SORT_STRING);
        return $inventory;
    }

    /** @return array{string,string,string} */
    public static function prepareCheckout(CommandExecutor $runner, string $root, string $directory): array
    {
        if (!is_file($root . '/vendor/autoload.php')) {
            throw new RuntimeException('Install Composer dependencies first.');
        }
        if (!is_file($root . '/scripts/vendor/autoload.php')) {
            throw new RuntimeException('Install workflow tooling first: composer --working-dir=scripts install');
        }
        $dependencies = ['vendor', 'scripts/vendor'];
        if (is_file($root . '/relay/composer.json')) {
            if (!is_file($root . '/relay/vendor/autoload.php')) {
                throw new RuntimeException('Install registry tooling first: composer --working-dir=relay install --no-dev');
            }
            $dependencies[] = 'relay/vendor';
        }
        self::validateDependencies($root);
        self::validateTooling($root);
        $source = $directory . '/source';
        $revision = Source::snapshotWorktree($runner, $root, $source);
        $archive = $directory . '/checkout.tar';
        $runner->run(new ProcessSpec(['tar', '--exclude=__pycache__', '--exclude=.phpunit.cache', '-cf', $archive,
            '-C', $source, '.', '-C', $root, ...$dependencies]));
        return [$source, $revision, $archive];
    }

    /** @param non-empty-list<non-empty-list<string>> $commands */
    public static function runCheck(Client $docker, string $image, string $archive, array $commands, ApplicationLayout $layout, ResourceLedger $ledger, float $cleanupSeconds): int
    {
        $inspection = json_decode($docker->run(['image', 'inspect', '--', $image])->stdout, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($inspection) || !array_is_list($inspection) || count($inspection) !== 1 || !is_array($inspection[0])
            || ApplicationLayout::fromImage($inspection[0])->toArray() !== $layout->toArray()) {
            throw new RuntimeException('Static-check image layout differs from the selected source layout.');
        }
        $name = 'baander-check-' . bin2hex(random_bytes(6));
        return $ledger->scoped(static function () use ($docker, $image, $archive, $commands, $layout, $ledger, $name): int {
            $ledger->create(ResourceKind::Container, $name, ['--user', '0:0', '--network', 'none',
                '--workdir', $layout->root, '--entrypoint', 'sh',
                '--env', 'APP_ENV=test', '--env', 'APP_DEBUG=0', '--env', 'XDEBUG_MODE=off',
                $image, '-ec', 'exec sleep infinity']);
            $docker->run(['start', $name]);
            $docker->run(['cp', $archive, $name . ':/tmp/checkout.tar'], timeout: null);
            $provision = <<<'SH'
                umask 077
                rm -rf APPLICATION_ROOT
                mkdir -p APPLICATION_ROOT
                tar -xf /tmp/checkout.tar -C APPLICATION_ROOT
                rm /tmp/checkout.tar
                cp APPLICATION_ROOT/.env.example APPLICATION_ROOT/.env
                mkdir -p APPLICATION_ROOT/var
                chown -R www-data:www-data APPLICATION_ROOT
                SH;
            $docker->run(['exec', $name, 'sh', '-ec', str_replace('APPLICATION_ROOT', escapeshellarg($layout->root), $provision)]);
            foreach ($commands as $command) {
                $status = $docker->run(
                    ['exec', '--user', 'www-data', $name, ...self::UMASK, ...$command],
                    timeout: null,
                    check: false,
                    interactive: true,
                )->exitCode;
                if ($status !== 0) {
                    return $status;
                }
            }
            return 0;
        }, $cleanupSeconds);
    }

    /**
     * Builds the CI image of a source snapshot under the ledger's ownership. A call for a
     * snapshot whose image the ledger already holds returns that image's tag without building.
     */
    public static function checkImage(Client $docker, ImageCatalog $images, ImageLedger $ledger, string $source, string $revision): string
    {
        $tag = 'baander-check:' . $revision . '-' . $ledger->token;
        $existing = $docker->run(['image', 'inspect', '--format', '{{json .Config.Labels}}', $tag], check: false);
        if ($existing->exitCode === 0) {
            $labels = json_decode($existing->stdout, true, flags: JSON_THROW_ON_ERROR);
            if (is_array($labels) && ($labels[self::OWNER_LABEL] ?? null) === $ledger->token) {
                return $tag;
            }
        }
        $ledger->intend($tag);
        $options = new BuildOptions(labels: [self::OWNER_LABEL => $ledger->token], provenance: false);
        new ApplicationImage($docker, $images)->build($source, 'ci', $revision, $tag, options: $options);
        $ledger->observe($tag);
        return $tag;
    }

    /**
     * @param list<string> $arguments
     * @return array{image:?string,context:?string,keep:?string,remove:?string,commands:list<non-empty-list<string>>}|null null for --help
     */
    private static function options(array $arguments): ?array
    {
        $options = ['image' => null, 'context' => null, 'keep' => null, 'remove' => null, 'commands' => []];
        $names = ['--image' => 'image', '--docker-context' => 'context', '--keep-image' => 'keep', '--remove-image' => 'remove', '--command' => 'commands'];
        while ($arguments !== []) {
            $argument = array_shift($arguments);
            if (in_array($argument, ['--help', '-h'], true)) {
                return null;
            }
            if ($argument === '--' || !str_starts_with($argument, '-')) {
                $command = $argument === '--' ? $arguments : [$argument, ...$arguments];
                if ($command !== []) {
                    $options['commands'][] = $command;
                }
                break;
            }
            [$name, $value] = str_contains($argument, '=') ? explode('=', $argument, 2) : [$argument, null];
            $option = $names[$name] ?? throw new \InvalidArgumentException('Unknown option: ' . $argument);
            $value ??= array_shift($arguments) ?? throw new \InvalidArgumentException('Missing value for ' . $name . '.');
            if ($option !== 'commands') {
                $options[$option] = $value;
            } elseif (trim($value) === '') {
                throw new \InvalidArgumentException('An empty --command checks nothing.');
            } else {
                $options['commands'][] = ['sh', '-c', $value];
            }
        }
        if ($options['remove'] !== null) {
            if ($options['commands'] !== [] || $options['image'] !== null || $options['context'] !== null || $options['keep'] !== null) {
                throw new \InvalidArgumentException('Supply --remove-image on its own.');
            }
        } elseif ($options['commands'] === []) {
            throw new \InvalidArgumentException('Supply a check command with --command or after --.');
        }
        return $options;
    }

    /** @param list<string> $arguments */
    public static function main(array $arguments, string $root): int
    {
        $options = self::options($arguments);
        if ($options === null) {
            fwrite(STDOUT, self::USAGE);
            return 0;
        }
        $environment = getenv();
        $configuration = ToolingConfiguration::forRepository($root, $environment, $options['context'] === null ? [] : ['docker' => ['context' => $options['context']]]);
        if ($options['remove'] !== null) {
            self::removeKeptImage($options['remove'], $environment, $configuration->budgets->seconds('cleanup'));
            return 0;
        }
        ['image' => $image, 'keep' => $keep, 'commands' => $commands] = $options;
        $directory = sys_get_temp_dir() . '/baander-check-' . bin2hex(random_bytes(12));
        // A kept image outlives this call, and so do its ownership receipt and the Docker
        // transport that receipt names.
        $imageState = $image === null && $keep !== null ? $keep : $directory;
        $executor = null;
        $docker = null;
        $imageLedger = null;
        $ownsDirectory = false;
        $primary = null;
        $status = 0;
        try {
            if (!mkdir($directory, 0700)) {
                throw new RuntimeException('Cannot create static-check workspace.');
            }
            $ownsDirectory = true;
            $executor = new EngineExecutor(ExecutionContext::bounded($configuration->budgets->seconds('backend'), $environment));
            $docker = new Client($executor, new TargetResolver($executor, $environment)->resolve($configuration->docker, $imageState . '/transport'), $environment);
            $ledger = new ResourceLedger($directory . '/resources.json', $docker, $environment);
            [$source, $revision, $archive] = self::prepareCheckout($executor, $root, $directory);
            if ($image === null) {
                $imageLedger = new ImageLedger($imageState . '/images.json', $docker);
                $image = self::checkImage($docker, $configuration->images, $imageLedger, $source, $revision);
            }
            if ($keep !== null && file_put_contents($keep . '/image', $image) === false) {
                throw new RuntimeException('Cannot record the kept image.');
            }
            $status = self::runCheck($docker, $image, $archive, $commands, ApplicationLayout::load($source . '/packages/baander-configuration/resources/application-layout.json'), $ledger, $configuration->budgets->seconds('cleanup'));
            return $status;
        } catch (\Throwable $error) {
            $primary = $error;
            throw $error;
        } finally {
            $errors = [];
            try {
                $executor?->close();
            } catch (\Throwable $error) {
                $errors[] = $error->getMessage();
            }
            try {
                $cleanup = new EngineExecutor(ExecutionContext::bounded($configuration->budgets->seconds('cleanup'), $environment, ignoreCancellation: true));
                try {
                    if ($keep === null && $imageLedger !== null && $docker !== null) {
                        $report = $imageLedger->cleanup(new Client($cleanup, $docker->target, $environment));
                        if (!$report->successful()) {
                            $errors[] = $report->message();
                        }
                    }
                    // A remaining ownership receipt keeps the workspace for recovery.
                    if ($ownsDirectory && array_filter([$directory . '/resources.json', $directory . '/images.json'], static fn(string $receipt): bool => file_exists($receipt) || is_link($receipt)) === []) {
                        $cleanup->run(new ProcessSpec(['rm', '-rf', '--', $directory]));
                    }
                } finally {
                    $cleanup->close();
                }
            } catch (\Throwable $error) {
                $errors[] = $error->getMessage();
            }
            if ($errors !== []) {
                throw new RuntimeException(($primary !== null ? $primary->getMessage() . '; ' : '') . 'Static-check staging cleanup failed: ' . implode('; ', $errors), $primary !== null ? ($primary->getCode() ?: 1) : ($status ?: 1), $primary);
            }
        }
    }

    /**
     * Removes the image a --keep-image call left in the directory, then the files those calls
     * created there and the directory itself. A directory holding anything else stays.
     *
     * @param array<string,string> $environment
     */
    private static function removeKeptImage(string $directory, array $environment, float $seconds): void
    {
        $receipt = $directory . '/images.json';
        if (file_exists($receipt) || is_link($receipt)) {
            $state = json_decode((string) file_get_contents($receipt), true, flags: JSON_THROW_ON_ERROR);
            $target = is_array($state) && is_array($state['target'] ?? null) ? $state['target'] : [];
            $executor = new EngineExecutor(ExecutionContext::bounded($seconds, $environment, ignoreCancellation: true));
            try {
                // The receipt's own target, like ResourceLedger::recover, so removal reaches the daemon that built the image.
                $docker = new Client($executor, Target::fromArray($target), $environment);
                $report = new ImageLedger($receipt, $docker)->cleanup($docker);
            } finally {
                $executor->close();
            }
            if (!$report->successful()) {
                throw new RuntimeException($report->message());
            }
        }
        foreach (['transport/ca.pem', 'transport/cert.pem', 'transport/key.pem', 'image', 'images.json.lock'] as $name) {
            if ((is_file($directory . '/' . $name) || is_link($directory . '/' . $name)) && !unlink($directory . '/' . $name)) {
                throw new RuntimeException('Cannot remove ' . $directory . '/' . $name);
            }
        }
        foreach ([$directory . '/transport', $directory] as $path) {
            if (is_dir($path) && !rmdir($path)) {
                throw new RuntimeException('Cannot remove the kept-image directory: ' . $path);
            }
        }
    }
}
