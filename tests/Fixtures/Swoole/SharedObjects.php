<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Swoole;

use ArrayObject;
use Closure;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;
use SplObjectStorage;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\BlockingContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\ContextualProxy;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\BaseServicePool;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePool;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use UnitEnum;
use WeakMap;

/**
 * The state that all requests of one worker share, read at one moment: the properties of every object that the
 * container's shared services reach without a pool between them, of every object that two instances of one pool
 * reach, and the static properties of the loaded classes.
 */
final readonly class SharedObjects
{
    private const int DEPTH = 14;
    private const int LARGEST_LISTED_ARRAY = 40;
    private const int LARGEST_WALKED_ARRAY = 3000;

    /**
     * @param array<string, string> $values by class, object and property
     * @param list<string> $known class and property of each text that is one of the traces
     */
    private function __construct(private array $values, public array $known, public int $objects)
    {
    }

    /** @param list<string> $traces texts that only one request could have left, such as its member's ID */
    public static function read(Container $container, ServicePoolContainer $pools, array $traces = []): self
    {
        $shared = [];
        foreach ([[Container::class, 'services'], [Container::class, 'privates'], [BlockingContainer::class, 'lazyInitializedShared']] as [$class, $property]) {
            self::collect(new ReflectionProperty($class, $property)->getValue($container), $shared, self::DEPTH);
        }
        $shared += self::behindPools($pools, $shared);

        $values = [];
        $known = [];
        foreach ($shared as $id => $object) {
            foreach ((array) $object as $name => $value) {
                $property = '::' . substr((string) strrchr("\0" . $name, "\0"), 1);
                $values[$object::class . '#' . $id . $property] = self::describe($value);
                if (self::holds($value, $traces)) {
                    $known[$object::class . $property] = true;
                }
            }
            if ($object instanceof SplObjectStorage || $object instanceof ArrayObject || $object instanceof WeakMap) {
                $values[$object::class . '#' . $id . '::count()'] = (string) count($object);
            }
        }

        return new self($values + self::statics(), array_keys($known), count($shared));
    }

    /** @param list<string> $traces */
    private static function holds(mixed $value, array $traces): bool
    {
        return is_array($value)
            ? count($value) <= self::LARGEST_WALKED_ARRAY && array_any($value, static fn (mixed $element): bool => self::holds($element, $traces))
            : is_string($value) && in_array($value, $traces, true);
    }

    /** @return list<string> class and property of each value that differs from the other reading, without what only one of them knows */
    public function differences(self $other): array
    {
        $names = [];
        foreach (array_intersect_key($this->values, $other->values) as $key => $value) {
            if ($value !== $other->values[$key]) {
                $names[(string) preg_replace('/#\d+/', '', $key)] = true;
            }
        }

        return array_keys($names);
    }

    /** @param array<int, object> $found by object ID */
    private static function collect(mixed $value, array &$found, int $depth): void
    {
        if (is_array($value)) {
            if (count($value) <= self::LARGEST_WALKED_ARRAY) {
                foreach ($value as $element) {
                    if (is_array($element) || is_object($element)) {
                        self::collect($element, $found, $depth);
                    }
                }
            }

            return;
        }
        if (!is_object($value) || $depth === 0 || isset($found[spl_object_id($value)]) || self::isOwnWorld($value)) {
            return;
        }
        $found[spl_object_id($value)] = $value;
        if ($value instanceof Closure) {
            $function = new ReflectionFunction($value);
            self::collect([$function->getClosureThis(), ...array_values($function->getClosureUsedVariables())], $found, $depth - 1);

            return;
        }
        self::collect((array) $value, $found, $depth - 1);
    }

    /** What each coroutine has for itself, and what has no state of its own. */
    private static function isOwnWorld(object $object): bool
    {
        return $object instanceof ContextualProxy || $object instanceof ServicePool || $object instanceof ServicePoolContainer
            || $object instanceof Container || $object instanceof KernelInterface || $object instanceof Request || $object instanceof Response
            || $object instanceof UnitEnum || new ReflectionClass($object)->isUninitializedLazyObject($object);
    }

    /**
     * @param array<int, object> $shared
     * @return array<int, object>
     */
    private static function behindPools(ServicePoolContainer $pools, array $shared): array
    {
        $reached = [];
        $times = [];
        foreach ($pools->getPools() as $pool) {
            if (!$pool instanceof BaseServicePool) {
                continue;
            }
            $free = new ReflectionProperty(BaseServicePool::class, 'freePool')->getValue($pool);
            $assigned = new ReflectionProperty(BaseServicePool::class, 'assignedPool')->getValue($pool);
            foreach ([...array_column($free, 'service'), ...array_values($assigned)] as $instance) {
                $found = $shared;
                self::collect((array) $instance, $found, self::DEPTH);
                foreach (array_diff_key($found, $shared) as $id => $object) {
                    $reached[$id] = $object;
                    $times[$id] = ($times[$id] ?? 0) + 1;
                }
            }
        }

        return array_intersect_key($reached, array_filter($times, static fn (int $count): bool => $count > 1));
    }

    /** @return array<string, string> */
    private static function statics(): array
    {
        $values = [];
        foreach (get_declared_classes() as $name) {
            $class = new ReflectionClass($name);
            if ($class->isInternal()) {
                continue;
            }
            foreach ($class->getProperties(ReflectionProperty::IS_STATIC) as $property) {
                if ($property->getDeclaringClass()->getName() === $name && $property->isInitialized()) {
                    $values[$name . '::$' . $property->getName()] = self::describe($property->getValue());
                }
            }
        }

        return $values;
    }

    private static function describe(mixed $value, int $depth = 2): string
    {
        return match (true) {
            is_object($value) => $value::class . '#' . spl_object_id($value),
            is_array($value) => count($value) . ($depth === 0 || count($value) > self::LARGEST_LISTED_ARRAY ? '' : json_encode(
                array_map(static fn (mixed $element): string => self::describe($element, $depth - 1), $value),
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
            )),
            is_string($value) => strlen($value) . hash('xxh3', $value),
            is_resource($value) => get_resource_type($value),
            default => var_export($value, true),
        };
    }
}
