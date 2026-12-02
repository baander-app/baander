<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use Baander\Core\Secrets;
use Baander\DevQualification\Fixtures\FixtureSecrets;
use PHPUnit\Framework\TestCase;

final class FixtureSecretsTest extends TestCase
{
    public function testEveryFixtureSecretPassesTheBootRulesAndIsListedAsCommitted(): void
    {
        foreach (FixtureSecrets::ENVIRONMENT as $variable => $value) {
            $problem = $variable === 'AUTH_TOTP_ENCRYPTION_KEY'
                ? Secrets::base64KeyProblem($variable, $value)
                : Secrets::secretProblem($variable, $value);

            // The fixtures boot production kernels on these values; the preset refuses a committed value.
            self::assertNull($problem);
            self::assertTrue(Secrets::committed($value), $variable . ' of the fixture secrets is not listed as committed.');
        }
    }
}
