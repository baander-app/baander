<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Architecture;

use App\Shared\Interface\Controller\ApiResponsesTrait;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Compares what each controller method returns with the response that openapi.json documents
 * for it. Generated clients read a body by its schema, so a schema without the `data` wrapper
 * that the server sends gives them a type whose fields are never there.
 *
 * Only returns whose status and top-level keys stand in the source are compared: the helpers of
 * {@see ApiResponsesTrait}, a JsonResponse built from an array literal, and the controller's own
 * methods that return one of those.
 */
final class ResponseEnvelopeTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $spec;

    protected function setUp(): void
    {
        $this->spec = json_decode((string) file_get_contents(self::root() . '/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testEveryDocumentedSuccessBodyHasTheKeysThatTheControllerSends(): void
    {
        $problems = [];
        $compared = 0;

        foreach (self::controllers() as $file => $class) {
            foreach ($class->getMethods() as $method) {
                foreach (self::operations($method) as [$verb, $path]) {
                    $responses = $this->spec['paths'][$path][$verb]['responses'] ?? null;
                    if ($responses === null) {
                        continue;
                    }
                    foreach (self::bodies($class, $method) as [$status, $keys]) {
                        ++$compared;
                        $problem = $this->difference($responses[(string) $status] ?? null, $keys);
                        if ($problem !== null) {
                            $problems[] = sprintf('%s %s %d (%s): %s', strtoupper($verb), $path, $status, basename($file), $problem);
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(300, $compared, 'The reader no longer recognizes how the controllers answer.');
        self::assertSame([], $problems |> array_unique(...) |> array_values(...));
    }

    /**
     * @param array<string, mixed>|null $response the documented response
     * @param list<string>              $keys     the top-level keys that the controller sends
     */
    private function difference(?array $response, array $keys): ?string
    {
        if ($response === null) {
            return 'the status is not documented';
        }
        $schema = $this->resolve($response)['content']['application/json']['schema'] ?? null;
        if ($schema === null) {
            return $keys === [] ? null : 'the documented response has no JSON body';
        }
        $documented = $this->properties($schema);
        $missing = array_diff($keys, $documented);

        return $missing === [] ? null : sprintf(
            'sends %s, documented are %s',
            implode(', ', $missing),
            $documented === [] ? 'no properties' : implode(', ', $documented),
        );
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private function properties(array $schema): array
    {
        $schema = $this->resolve($schema);
        $properties = array_keys($schema['properties'] ?? []);
        foreach ([...$schema['allOf'] ?? [], ...$schema['oneOf'] ?? [], ...$schema['anyOf'] ?? []] as $part) {
            $properties = [...$properties, ...$this->properties($part)];
        }

        return array_values(array_unique($properties));
    }

    /**
     * @param array<string, mixed> $value
     *
     * @return array<string, mixed>
     */
    private function resolve(array $value): array
    {
        while (isset($value['$ref'])) {
            $path = ltrim((string) $value['$ref'], '#/');
            $value = $this->spec;
            foreach (explode('/', $path) as $key) {
                $value = $value[$key];
            }
        }

        return $value;
    }

    /** @return iterable<string, Stmt\Class_> */
    private static function controllers(): iterable
    {
        $parser = new ParserFactory()->createForHostVersion();
        foreach (Finder::create()->files()->in(self::root() . '/src')->path('Interface')->name('*Controller*.php') as $file) {
            $traverser = new NodeTraverser(new NameResolver());
            $tree = $traverser->traverse($parser->parse($file->getContents()) ?? []);
            foreach (new NodeFinder()->findInstanceOf($tree, Stmt\Class_::class) as $class) {
                yield $file->getPathname() => $class;
            }
        }
    }

    /** @return list<array{string, string}> the verb and path of each documented operation of the method */
    private static function operations(Stmt\ClassMethod $method): array
    {
        $operations = [];
        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (preg_match('/^OpenApi\\\\Spec\\\\Operation\\\\(\w+)$/', $attribute->name->toString(), $verb) !== 1) {
                    continue;
                }
                foreach ($attribute->args as $argument) {
                    if ($argument->name?->toString() === 'path' && $argument->value instanceof Scalar\String_) {
                        $operations[] = [strtolower($verb[1]), $argument->value->value];
                    }
                }
            }
        }

        return $operations;
    }

    /**
     * @param list<string> $visited names of the methods that led here
     *
     * @return list<array{int, list<string>}> the status and top-level keys of each success body
     */
    private static function bodies(Stmt\Class_ $class, Stmt\ClassMethod $method, array $visited = []): array
    {
        $bodies = [];
        foreach (self::returned($method) as $expression) {
            $body = self::body($expression);
            if ($body !== null) {
                $bodies[] = $body;
                continue;
            }
            if (!$expression instanceof Expr\MethodCall || !$expression->var instanceof Expr\Variable
                || $expression->var->name !== 'this' || !$expression->name instanceof Node\Identifier) {
                continue;
            }
            $name = $expression->name->toString();
            $own = $class->getMethod($name);
            if ($own !== null && !in_array($name, $visited, true)) {
                $bodies = [...$bodies, ...self::bodies($class, $own, [...$visited, $name])];
            }
        }

        return array_values(array_filter($bodies, static fn (array $body): bool => $body[0] >= 200 && $body[0] < 300));
    }

    /** @return list<Expr> the expressions that the method itself returns, not those of closures in it */
    private static function returned(Stmt\ClassMethod $method): array
    {
        $expressions = [];
        $pending = $method->stmts ?? [];
        while ($pending !== []) {
            $node = array_shift($pending);
            if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction || $node instanceof Stmt\Class_) {
                continue;
            }
            if ($node instanceof Stmt\Return_ && $node->expr !== null) {
                $expressions = [...$expressions, ...self::alternatives($node->expr)];
            }
            foreach ($node->getSubNodeNames() as $name) {
                foreach (is_array($node->$name) ? $node->$name : [$node->$name] as $child) {
                    if ($child instanceof Node) {
                        $pending[] = $child;
                    }
                }
            }
        }

        return $expressions;
    }

    /** @return list<Expr> */
    private static function alternatives(Expr $expression): array
    {
        return match (true) {
            $expression instanceof Expr\Ternary => [
                ...self::alternatives($expression->if ?? $expression->cond), ...self::alternatives($expression->else),
            ],
            $expression instanceof Expr\Match_ => array_merge(
                ...array_map(static fn (Node\MatchArm $arm): array => self::alternatives($arm->body), $expression->arms),
            ),
            default => [$expression],
        };
    }

    /** @return array{int, list<string>}|null the status and the keys, when both stand in the source */
    private static function body(Expr $expression): ?array
    {
        if ($expression instanceof Expr\New_ && $expression->class instanceof Node\Name
            && $expression->class->toString() === JsonResponse::class) {
            return self::known(self::statusCode($expression->args[1] ?? null, 200), self::keys($expression->args[0] ?? null));
        }
        if (!$expression instanceof Expr\MethodCall || !$expression->name instanceof Node\Identifier) {
            return null;
        }

        return match ($expression->name->toString()) {
            'successResponse' => self::known(self::statusCode($expression->args[1] ?? null, 200), ['data']),
            'paginatedResponse', 'cursorPaginatedResponse' => [200, ['data', 'meta']],
            'json' => self::known(self::statusCode($expression->args[1] ?? null, 200), self::keys($expression->args[0] ?? null)),
            'created' => self::known(201, self::keys($expression->args[0] ?? null)),
            default => null,
        };
    }

    /**
     * @param list<string>|null $keys
     *
     * @return array{int, list<string>}|null
     */
    private static function known(?int $status, ?array $keys): ?array
    {
        return $status === null || $keys === null ? null : [$status, $keys];
    }

    private static function statusCode(?Node $argument, int $default): ?int
    {
        $value = $argument instanceof Node\Arg ? $argument->value : null;

        return match (true) {
            $argument === null => $default,
            $value instanceof Scalar\Int_ => $value->value,
            $value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier
                => (int) constant($value->class->toString() . '::' . $value->name->toString()),
            default => null,
        };
    }

    /** @return list<string>|null */
    private static function keys(?Node $argument): ?array
    {
        $value = $argument instanceof Node\Arg ? $argument->value : null;
        if (!$value instanceof Expr\Array_) {
            return null;
        }
        $keys = [];
        foreach ($value->items as $item) {
            if (!$item->key instanceof Scalar\String_) {
                return null;
            }
            $keys[] = $item->key->value;
        }

        return $keys;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 4);
    }
}
