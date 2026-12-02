<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Kernel;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

/**
 * `auth.passkey.algorithms` is checked when the application's container is built, so an
 * identifier without a verifier stops a deploy instead of the first passkey registration.
 */
final class PasskeyAlgorithmConfigurationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-passkey-algorithms-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /** -48 is ML-DSA-44 in the COSE algorithm registry; nothing here verifies its signatures. */
    public function testAContainerConfiguredWithAnIdentifierWithoutAVerifierIsNotBuilt(): void
    {
        $kernel = $this->kernelConfiguredWith([-7, -48]);

        try {
            $kernel->boot();
            self::fail('The container was built with an algorithm nothing verifies.');
        } catch (LogicException $refusal) {
            self::assertStringContainsString('auth.passkey.algorithms', $refusal->getMessage());
            self::assertStringContainsString('-48', $refusal->getMessage());
        }
    }

    /**
     * The application kernel with its own cache directory and this list in place of the
     * configured one, set by a pass that runs before the application's own passes.
     *
     * @param list<int> $algorithms COSE algorithm identifiers
     */
    private function kernelConfiguredWith(array $algorithms): Kernel
    {
        return new class($this->directory, $algorithms) extends Kernel {
            /** @param list<int> $algorithms */
            public function __construct(private readonly string $directory, private readonly array $algorithms)
            {
                parent::__construct('test', false);
            }

            public function getProjectDir(): string
            {
                return dirname(__DIR__, 3);
            }

            public function getCacheDir(): string
            {
                return $this->directory . '/cache';
            }

            public function getLogDir(): string
            {
                return $this->directory . '/logs';
            }

            protected function build(ContainerBuilder $container): void
            {
                parent::build($container);
                $container->addCompilerPass(new class($this->algorithms) implements CompilerPassInterface {
                    /** @param list<int> $algorithms */
                    public function __construct(private readonly array $algorithms)
                    {
                    }

                    public function process(ContainerBuilder $container): void
                    {
                        $container->setParameter('auth.passkey.algorithms', $this->algorithms);
                    }
                }, priority: 100);
            }
        };
    }
}
