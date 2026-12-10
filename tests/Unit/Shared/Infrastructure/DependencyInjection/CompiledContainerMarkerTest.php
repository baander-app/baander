<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\DependencyInjection;

use App\Shared\Infrastructure\DependencyInjection\CompiledContainerMarker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CompiledContainerMarkerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-compiled-marker-' . (random_bytes(8) |> bin2hex(...));
        mkdir($this->directory . '/cache', 0700, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAProcessOfTheCompilingBuildAcceptsTheCompile(): void
    {
        $this->addToAssertionCount(1);
        $this->marker(str_repeat('a', 64))->write($this->directory . '/cache');
        $this->marker(str_repeat('a', 64) . "\n")->assertMatches($this->directory . '/cache');
    }

    public function testAProcessOfAnotherBuildRefusesNamingBothBuilds(): void
    {
        $this->marker(str_repeat('a', 64))->write($this->directory . '/cache');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('belongs to application build ' . str_repeat('a', 64) . ', this process runs build ' . str_repeat('b', 64));
        $this->marker(str_repeat('b', 64))->assertMatches($this->directory . '/cache');
    }

    public function testACacheWithoutACompleteCompileIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('belongs to application build none');
        $this->marker(str_repeat('a', 64))->assertMatches($this->directory . '/cache');
    }

    public function testAMalformedBuildIdentityIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is missing or malformed');
        $this->marker('not-a-hash')->write($this->directory . '/cache');
    }

    private function marker(string $identity): CompiledContainerMarker
    {
        file_put_contents($this->directory . '/build', $identity);

        return new CompiledContainerMarker($this->directory . '/build');
    }
}
