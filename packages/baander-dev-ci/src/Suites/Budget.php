<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Configuration\ToolingConfiguration;

/** A suite's time budget: a named tooling budget, a bound fixed in the suite, or none. */
final readonly class Budget
{
    private const array SOURCES = [
        'defaults' => 'the defaults',
        'local' => 'dev.local.json',
        'environment' => 'the environment',
        'flags' => 'flags',
    ];

    /** @param list<string> $overrides environment variables or flags that raise or lower the budget */
    public function __construct(public ?string $name, public ?int $seconds, public array $overrides) {}

    public function describe(ToolingConfiguration $configuration): string
    {
        if ($this->name === null) {
            return $this->seconds === null ? 'none; the suite runs unbounded' : $this->seconds . ' s, fixed by the suite';
        }
        $source = $configuration->provenance['budgets.' . $this->name] ?? 'defaults';
        $description = sprintf(
            '%s s (budget %s, from %s',
            $configuration->budgets->seconds($this->name),
            $this->name,
            self::SOURCES[$source] ?? $source,
        );
        return $description . ($this->overrides === [] ? ')' : '; override with ' . implode(' or ', $this->overrides) . ')');
    }
}
