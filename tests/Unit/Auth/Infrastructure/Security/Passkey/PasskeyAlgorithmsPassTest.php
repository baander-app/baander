<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security\Passkey;

use App\Auth\Infrastructure\Security\Passkey\PasskeyAlgorithmsPass;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Yaml\Yaml;

/** The build-time check of `auth.passkey.algorithms`, the COSE identifiers a passkey may register with. */
final class PasskeyAlgorithmsPassTest extends TestCase
{
    public function testTheShippedListIsAccepted(): void
    {
        $shipped = Yaml::parseFile(dirname(__DIR__, 6) . '/config/packages/auth.yaml')['parameters']['auth.passkey.algorithms'];
        self::assertNotSame([], $shipped);

        new PasskeyAlgorithmsPass()->process($this->containerConfiguredWith($shipped));

        $this->addToAssertionCount(1);
    }

    /** -48 and -49 are ML-DSA-44 and ML-DSA-65 in the COSE algorithm registry; nothing here verifies their signatures. */
    public function testEveryIdentifierWithoutAVerifierIsNamed(): void
    {
        try {
            new PasskeyAlgorithmsPass()->process($this->containerConfiguredWith([-7, -48, -8, -49]));
            self::fail('The list names algorithms nothing verifies.');
        } catch (LogicException $refusal) {
            self::assertStringStartsWith('auth.passkey.algorithms lists COSE algorithm identifiers without a verifier: -48, -49.', $refusal->getMessage());
        }
    }

    /** @param array<array-key, mixed> $algorithms */
    private function containerConfiguredWith(array $algorithms): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('auth.passkey.algorithms', $algorithms);

        return $container;
    }
}
