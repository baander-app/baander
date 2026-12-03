<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Fixtures;

use Baander\Core\Secrets;
use PHPUnit\Framework\TestCase;

/**
 * The secret the test environment tags access tokens with is public. It meets the floor, so
 * the suites run on it, and it is listed as committed, so the deployment preset refuses it.
 */
final class AccessTokenTestSecretTest extends TestCase
{
    public function testTheCommittedTestSecretMeetsTheFloorAndIsListedAsCommitted(): void
    {
        $contents = file_get_contents(dirname(__DIR__, 4) . '/tests/Fixtures/Auth/access-token.secret');
        self::assertIsString($contents);
        $secret = rtrim($contents, "\n");

        self::assertNull(Secrets::secretProblem('The access token test secret', $secret));
        self::assertTrue(Secrets::committed($secret), 'tests/Fixtures/Auth/access-token.secret is not in Secrets::COMMITTED_TEST_VALUES.');
    }
}
