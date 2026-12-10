<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Kernel;

use App\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SharedCompiledContainerTest extends TestCase
{
    /**
     * A process on the deployment's shared cache boots only from its own build's compile: here
     * neither the compile step's marker nor a production build identity exists, so it refuses
     * before compiling a container of its own into the shared directory.
     */
    public function testAProcessOnTheSharedCacheRefusesACompileItCannotMatchToItsBuild(): void
    {
        $directory = sys_get_temp_dir() . '/baander-shared-cache-' . (random_bytes(8) |> bin2hex(...));
        $previous = $_ENV['BAANDER_SHARED_KERNEL_CACHE'] ?? null;
        $kernel = new SharedCompiledContainerKernel($directory . '/test');
        try {
            $_ENV['BAANDER_SHARED_KERNEL_CACHE'] = '1';
            $kernel->boot();
            self::fail('Booted from a shared cache without a matching compile.');
        } catch (\RuntimeException $refusal) {
            self::assertStringContainsString('application build', $refusal->getMessage());
            self::assertDirectoryDoesNotExist($directory . '/test');
        } finally {
            if ($previous === null) {
                unset($_ENV['BAANDER_SHARED_KERNEL_CACHE']);
            } else {
                $_ENV['BAANDER_SHARED_KERNEL_CACHE'] = $previous;
            }
            new Filesystem()->remove($directory);
        }
    }
}

final class SharedCompiledContainerKernel extends Kernel
{
    public function __construct(private readonly string $cacheDirectory)
    {
        parent::__construct('test', false);
    }

    public function getCacheDir(): string
    {
        return $this->cacheDirectory;
    }
}
