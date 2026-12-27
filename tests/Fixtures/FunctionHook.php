<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use Closure;

/**
 * Runs an action once, right before the code of a namespace calls one of PHP's functions, to put an
 * event between two steps of one method. PHP remembers which function a call reached, so the test
 * runs in a process of its own (#[RunInSeparateProcess]) and hooks before the code runs.
 */
final class FunctionHook
{
    /** @var array<string, Closure(): void> */
    private static array $actions = [];

    /**
     * @param list<string>    $functions function names in the namespace of the calling code; the first call of any of them runs the action
     * @param Closure(): void $action
     */
    public static function beforeFirstCall(array $functions, Closure $action): void
    {
        foreach ($functions as $function) {
            self::$actions[$function] = $action;
            $separator = (int) strrpos($function, '\\');
            if (!function_exists($function)) {
                eval(sprintf(
                    'namespace %s; function %s(mixed ...$arguments): mixed { \%s::run(); return \%s(...$arguments); }',
                    substr($function, 0, $separator),
                    substr($function, $separator + 1),
                    self::class,
                    substr($function, $separator + 1),
                ));
            }
        }
    }

    public static function run(): void
    {
        $action = array_first(self::$actions);
        self::$actions = [];
        $action?->__invoke();
    }
}
