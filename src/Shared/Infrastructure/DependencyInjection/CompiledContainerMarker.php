<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\DependencyInjection;

/**
 * Ties a shared compiled-container cache to the application build that compiled it. The
 * production image stage records a content hash of the application tree, which the worker
 * image inherits; the compile step writes it into the cache root, and a process that boots
 * from that cache compares it with its own.
 */
final readonly class CompiledContainerMarker
{
    public const string BUILD_IDENTITY_FILE = '/usr/share/baander/application-build';
    public const string MARKER_FILE = 'application-build';

    public function __construct(private string $buildIdentityFile = self::BUILD_IDENTITY_FILE) {}

    public function write(string $cacheRoot): void
    {
        $marker = $cacheRoot . '/' . self::MARKER_FILE;
        if (file_put_contents($marker . '.tmp', $this->buildIdentity()) === false || !rename($marker . '.tmp', $marker)) {
            throw new \RuntimeException('The compiled container marker could not be written.');
        }
    }

    public function assertMatches(string $cacheRoot): void
    {
        $build = $this->buildIdentity();
        $marker = @file_get_contents($cacheRoot . '/' . self::MARKER_FILE);
        $compiled = $marker === false ? 'none' : trim($marker);
        if ($compiled !== $build) {
            throw new \RuntimeException(sprintf('The shared compiled container belongs to application build %s, this process runs build %s; restart the deployment to compile again.', $compiled, $build));
        }
    }

    private function buildIdentity(): string
    {
        $identity = @file_get_contents($this->buildIdentityFile);
        if ($identity === false || preg_match('/\A[a-f0-9]{64}\z/D', $identity = trim($identity)) !== 1) {
            throw new \RuntimeException('The application build identity at ' . $this->buildIdentityFile . ' is missing or malformed.');
        }

        return $identity;
    }
}
