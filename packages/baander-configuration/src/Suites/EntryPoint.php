<?php

declare(strict_types=1);

namespace Baander\Configuration\Suites;

final readonly class EntryPoint
{
    /** @param array<string,string> $ini PHP ini settings the entry needs, by directive */
    public function __construct(public string $id, public EntryKind $kind, public array $ini) {}

    /**
     * The command that starts this entry through `scripts/test.php`; callers append its arguments.
     *
     * @return non-empty-list<string>
     */
    public function argv(string $root): array
    {
        $settings = [];
        foreach ($this->ini as $directive => $value) {
            $settings[] = '-d';
            $settings[] = $directive . '=' . $value;
        }
        return [PHP_BINARY, ...$settings, $root . '/scripts/test.php', $this->kind->subcommand(), $this->id];
    }
}
