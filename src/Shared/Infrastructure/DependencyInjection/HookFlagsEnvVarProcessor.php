<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\DependencyInjection;

use App\Shared\Infrastructure\Swoole\HookFlags;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/** Turns the operator's choice whether queries yield into the hook flags of the web server, when it starts. */
final class HookFlagsEnvVarProcessor implements EnvVarProcessorInterface
{
    public function getEnv(string $prefix, string $name, \Closure $getEnv): int
    {
        $queriesYield = filter_var($getEnv($name), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
            ?? throw new \InvalidArgumentException($name . ' must be true or false.');

        return HookFlags::webServer($queriesYield);
    }

    public static function getProvidedTypes(): array
    {
        return ['baander_web_hooks' => 'int'];
    }
}
