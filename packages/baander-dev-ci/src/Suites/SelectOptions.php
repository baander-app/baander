<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use InvalidArgumentException;

/** The options of `scripts/test.php select`. */
final readonly class SelectOptions
{
    private const array VALUED = ['--base', '--head', '--format', '--replay'];

    private function __construct(public ?string $base, public ?string $head, public bool $github, public ?int $replay) {}

    /** @param list<string> $arguments */
    public static function parse(array $arguments): self
    {
        $values = [];
        for ($at = 0; $at < count($arguments); $at++) {
            [$name, $value] = str_contains($arguments[$at], '=') ? explode('=', $arguments[$at], 2) : [$arguments[$at], null];
            if (!in_array($name, self::VALUED, true)) {
                throw new InvalidArgumentException('Unknown select option: ' . $arguments[$at] . '.');
            }
            $value ??= $arguments[++$at] ?? null;
            if ($value === null || $value === '' || array_key_exists($name, $values)) {
                throw new InvalidArgumentException($name . ' takes one value.');
            }
            $values[$name] = $value;
        }
        $format = $values['--format'] ?? 'text';
        if (!in_array($format, ['text', 'github'], true)) {
            throw new InvalidArgumentException('--format is text or github.');
        }
        $replay = $values['--replay'] ?? null;
        if ($replay !== null && (preg_match('/^[1-9]\d{0,2}$/D', $replay) !== 1 || array_intersect_key($values, ['--base' => 0, '--head' => 0, '--format' => 0]) !== [])) {
            throw new InvalidArgumentException('--replay takes a count from 1 to 999 and no other option.');
        }
        return new self($values['--base'] ?? null, $values['--head'] ?? null, $format === 'github', $replay === null ? null : (int) $replay);
    }
}
