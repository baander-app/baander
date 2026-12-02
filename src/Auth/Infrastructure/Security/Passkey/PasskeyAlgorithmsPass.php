<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\Passkey;

use LogicException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Refuses a container whose `auth.passkey.algorithms` lists a COSE algorithm identifier
 * that PasskeyAlgorithms has no verifier for. The check runs when the container is built,
 * at deploy; one in PasskeyService would run at the first passkey request.
 */
final readonly class PasskeyAlgorithmsPass implements CompilerPassInterface
{
    private const string PARAMETER = 'auth.passkey.algorithms';

    public function process(ContainerBuilder $container): void
    {
        $configured = $container->getParameterBag()->resolveValue($container->getParameter(self::PARAMETER));
        if (!is_array($configured)) {
            throw new LogicException(sprintf('%s must be a list of COSE algorithm identifiers.', self::PARAMETER));
        }

        $verifiable = PasskeyAlgorithms::identifiers();
        $unverifiable = array_filter($configured, static fn (mixed $identifier): bool => !in_array($identifier, $verifiable, true));
        if ($unverifiable !== []) {
            throw new LogicException(sprintf(
                '%s lists COSE algorithm identifiers without a verifier: %s. Those with one: %s.',
                self::PARAMETER,
                implode(', ', array_map(json_encode(...), $unverifiable)),
                implode(', ', $verifiable),
            ));
        }
    }
}
