<?php

declare(strict_types=1);

namespace Baander\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * No constructor of the application calls its entity manager, connection or manager registry. They come from the
 * service pools of a web worker, where the call can wait for a free one, and the container builds services under one
 * lock: nobody else gets a new service until then. A call in a closure and a first-class callable run later and are
 * allowed.
 *
 * It sees only what the constructor itself calls on the three. It does not see such a call in another method that the
 * constructor calls, nor a call on a service that uses them, such as a repository.
 *
 * @implements Rule<MethodCall>
 */
final class DatabaseCallInConstructorRule implements Rule
{
    private const array DATABASE = ['Doctrine\DBAL\Connection', 'Doctrine\Persistence\ManagerRegistry', 'Doctrine\Persistence\ObjectManager'];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $scope->getClassReflection()?->getName() ?? '';
        if (!str_starts_with($class, 'App\\') || str_starts_with($class, 'App\\Tests\\')
            || $scope->getFunctionName() !== '__construct' || $scope->isInAnonymousFunction() || $node->isFirstClassCallable()) {
            return [];
        }
        $type = $scope->getType($node->var);
        foreach (self::DATABASE as $database) {
            if (new ObjectType($database)->isSuperTypeOf($type)->yes()) {
                return [
                    RuleErrorBuilder::message(sprintf(
                        'A constructor calls %s() on %s, which can wait for a pooled instance while the container builds no other service. Call it where its result is needed.',
                        $node->name instanceof Identifier ? $node->name->toString() : 'a method',
                        $type->getObjectClassNames()[0] ?? $database,
                    ))->identifier('baander.constructor.databaseCall')->build(),
                ];
            }
        }

        return [];
    }
}
