<?php

declare(strict_types=1);

namespace Baander\PHPStan\Tests\Rules;

use Baander\PHPStan\Rules\DatabaseCallInConstructorRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/** @extends RuleTestCase<DatabaseCallInConstructorRule> */
final class DatabaseCallInConstructorRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new DatabaseCallInConstructorRule();
    }

    public function testOnlyCallsThatRunInAConstructorAreReported(): void
    {
        $error = static fn (string $call, string $class): string => sprintf(
            'A constructor calls %s() on %s, which can wait for a pooled instance while the container builds no other service. Call it where its result is needed.',
            $call,
            $class,
        );

        $this->analyse([__DIR__ . '/data/database-call-in-constructor.php'], [
            [$error('getConnection', 'Doctrine\ORM\EntityManagerInterface'), 19],
            [$error('getManager', 'Doctrine\Persistence\ManagerRegistry'), 20],
            [$error('getDatabase', 'Doctrine\DBAL\Connection'), 21],
        ]);
    }
}
