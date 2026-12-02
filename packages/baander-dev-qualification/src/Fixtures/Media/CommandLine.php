<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Media;

/** Positional arguments and long options, in any order, for the fixture generators. */
final class CommandLine
{
    /**
     * @param list<string> $arguments The arguments after the script name.
     * @param list<string> $positionals Names in order; a trailing `?` marks an optional one.
     * @param array<string, string|bool|null> $options Long option names with defaults; a boolean default makes a flag.
     * @return array<string, string|bool|null>
     */
    public static function parse(array $arguments, array $positionals, array $options = []): array
    {
        $values = $options;
        $given = [];
        $literal = false;
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            if (!$literal && $argument === '--') {
                $literal = true;
                continue;
            }
            if (!$literal && str_starts_with($argument, '--')) {
                [$name, $inline] = str_contains($argument, '=') ? explode('=', substr($argument, 2), 2) : [substr($argument, 2), null];
                if (!array_key_exists($name, $options)) {
                    throw new \InvalidArgumentException('Unknown option --' . $name . '.');
                }
                if (is_bool($options[$name])) {
                    if ($inline !== null) {
                        throw new \InvalidArgumentException('Option --' . $name . ' takes no value.');
                    }
                    $values[$name] = true;
                    continue;
                }
                $value = $inline ?? $arguments[++$index] ?? throw new \InvalidArgumentException('Option --' . $name . ' needs a value.');
                $values[$name] = $value;
                continue;
            }
            $given[] = $argument;
        }
        $required = count(array_filter($positionals, static fn(string $name): bool => !str_ends_with($name, '?')));
        if (count($given) < $required || count($given) > count($positionals)) {
            throw new \InvalidArgumentException('Expected ' . implode(' ', $positionals) . '.');
        }
        foreach ($positionals as $position => $name) {
            $values[rtrim($name, '?')] = $given[$position] ?? null;
        }
        return $values;
    }
}
