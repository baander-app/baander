<?php

declare(strict_types=1);

namespace Baander\DevCi\Images;

use Baander\Configuration\Images\ImageCatalog;
use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\TargetResolver;
use Baander\Process\Execution\CommandExecutor;

/**
 * Copies the Docker Hub images the CI drills pull into a registry of the project's own, and selects
 * those copies for a job through the variables that override each image.
 *
 * A copy keeps its source's tag and digest under a flat repository name, `mirror-` and the source's
 * path with its slashes as dashes. Only a copy at the source's digest holds the pinned content, so a
 * new copy's digest is read back through its tag. A copy that is missing, unreadable or holds another
 * digest leaves its image on the source with a warning, so a mirror problem never fails a job. Every
 * registry call, the copy included, ends at the timeout, so a stalled transfer gets that warning too.
 */
final readonly class DrillImageMirror
{
    private const array ROLES = [
        'BAANDER_TEST_DOCKER_CLI_IMAGE' => 'operatorHelper',
        'BAANDER_TEST_REDIS_IMAGE' => 'fixtureRedis',
        'BAANDER_TEST_MAILPIT_IMAGE' => 'mailpit',
    ];
    /** The proxy drill builds this Dockerfile; a named build context keyed by its `FROM` string replaces its base. */
    private const string PROXY_DOCKERFILE = 'docker/nginx/Dockerfile.test';
    private const string PROXY_CONTEXT = 'BAANDER_CI_PROXY_BASE_CONTEXT';
    private const string DIGEST = '/^sha256:[a-f0-9]{64}$/D';

    /** @param array<string,string> $sources */
    public function __construct(private Client $docker, private string $registry, private array $sources, private float $timeout) {}

    /** @param array<string,string> $environment */
    public static function forRepository(string $root, array $environment, CommandExecutor $executor, string $transport, string $registry): self
    {
        $configuration = ToolingConfiguration::forRepository($root, $environment);
        return new self(
            new Client($executor, new TargetResolver($executor, $environment)->resolve($configuration->docker, $transport), $environment),
            $registry,
            self::sources($configuration->images, $root),
            $configuration->budgets->seconds('process'),
        );
    }

    /** @return array<string,string> each source reference, by the variable that selects its copy */
    public static function sources(ImageCatalog $images, string $root): array
    {
        $sources = array_map(static fn(string $role): string => $images->role($role)->reference, self::ROLES);
        $dockerfile = (string) @file_get_contents($root . '/' . self::PROXY_DOCKERFILE);
        if (preg_match_all('/^FROM\b.*$/mi', $dockerfile, $lines) !== 1 || preg_match('/^FROM[ \t]+(\S+)[ \t]*$/Di', $lines[0][0], $from) !== 1) {
            throw new \RuntimeException(self::PROXY_DOCKERFILE . ' must have one FROM line, which names only its base image.');
        }
        $sources[self::PROXY_CONTEXT] = $from[1];
        return $sources;
    }

    /** The copy of a source pinned by digest: `<registry>/mirror-<path with dashes>[:<tag>]@<digest>`. */
    public static function mirrorReference(string $registry, string $source): string
    {
        return implode('@', self::copyOf($registry, $source));
    }

    /** @return array{string, string} the copy's name with its tag, and the digest it must hold */
    private static function copyOf(string $registry, string $source): array
    {
        [$name, $digest] = explode('@', $source, 2) + [1 => ''];
        if (preg_match(self::DIGEST, $digest) !== 1) {
            throw new \InvalidArgumentException('A copy needs a source pinned by digest: ' . $source);
        }
        $tag = '';
        $colon = strrpos($name, ':');
        if ($colon !== false && $colon > (int) strrpos($name, '/')) {
            $tag = substr($name, $colon);
            $name = substr($name, 0, $colon);
        }
        $path = explode('/', $name);
        // Docker reads the first component as a registry host when it has a dot or a port, or is localhost.
        if (count($path) > 1 && preg_match('/[.:]|^localhost$/D', $path[0]) === 1) {
            array_shift($path);
        }
        return [$registry . '/mirror-' . implode('-', $path) . $tag, $digest];
    }

    /**
     * @param \Closure(string): void $warn
     * @return list<string> one line for each copy that holds its source's digest
     */
    public function copy(\Closure $warn): array
    {
        $lines = [];
        foreach ($this->sources as $source) {
            try {
                [$tag, $digest] = self::copyOf($this->registry, $source);
                $mirror = $tag . '@' . $digest;
                if ($this->holds($mirror, $digest)) {
                    $lines[] = $mirror . ' is already copied.';
                    continue;
                }
                $this->docker->run(['buildx', 'imagetools', 'create', '--tag', $tag, $source], timeout: $this->timeout);
                $copied = $this->digest($tag);
                if ($copied !== $digest) {
                    throw new \RuntimeException($tag . ' holds ' . $copied . ', not the source digest ' . $digest);
                }
                $lines[] = 'Copied ' . $source . ' to ' . $mirror . '.';
            } catch (\RuntimeException|\InvalidArgumentException $failure) {
                $warn('No copy of ' . $source . '; the drills pull it from its source. ' . $failure->getMessage());
            }
        }
        return $lines;
    }

    /**
     * @param \Closure(string): void $warn
     * @return list<string> a `$GITHUB_ENV` line for each copy that holds its source's digest
     */
    public function select(\Closure $warn): array
    {
        $lines = [];
        foreach ($this->sources as $variable => $source) {
            try {
                [$tag, $digest] = self::copyOf($this->registry, $source);
                $mirror = $tag . '@' . $digest;
                $held = $this->digest($mirror);
                if ($held !== $digest) {
                    throw new \RuntimeException($mirror . ' resolves to ' . $held);
                }
                $lines[] = $variable . '=' . ($variable === self::PROXY_CONTEXT ? $source . '=docker-image://' . $mirror : $mirror);
            } catch (\RuntimeException|\InvalidArgumentException $failure) {
                $warn($source . ' stays on its source. ' . $failure->getMessage());
            }
        }
        return $lines;
    }

    private function holds(string $mirror, string $digest): bool
    {
        try {
            return $this->digest($mirror) === $digest;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /** The digest the registry serves for the reference: the index digest of a multi-platform image. */
    private function digest(string $reference): string
    {
        $result = $this->docker->run(['buildx', 'imagetools', 'inspect', $reference, '--format', '{{json .Manifest}}'], timeout: $this->timeout);
        $manifest = json_decode($result->stdout, true);
        $digest = is_array($manifest) ? $manifest['digest'] ?? null : null;
        if (!is_string($digest) || preg_match(self::DIGEST, $digest) !== 1) {
            throw new \RuntimeException('The registry answered ' . $reference . ' without a digest.');
        }
        return $digest;
    }
}
