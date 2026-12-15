<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use InvalidArgumentException;

/**
 * The parsed command line of `scripts/test.php`; arguments after an entry id, and the options of
 * `select`, are kept verbatim.
 */
final readonly class Invocation
{
    /** @param list<string> $arguments */
    private function __construct(public Subcommand $subcommand, public string $id = '', public array $arguments = []) {}

    /** @param list<string> $arguments */
    public static function parse(array $arguments): self
    {
        $name = $arguments[0] ?? throw new InvalidArgumentException('Choose a subcommand: list, run, hook, child or select.');
        if (self::help($name)) {
            return new self(Subcommand::Help);
        }
        $subcommand = Subcommand::tryFrom($name)
            ?? throw new InvalidArgumentException('Unknown subcommand: ' . $name . '. Choose list, run, hook, child or select.');
        $rest = array_slice($arguments, 1);
        if ($subcommand === Subcommand::Help || self::help($rest[0] ?? '')) {
            return new self(Subcommand::Help);
        }
        if ($subcommand === Subcommand::List) {
            if ($rest !== []) {
                throw new InvalidArgumentException('list takes no arguments.');
            }
            return new self($subcommand);
        }
        if ($subcommand === Subcommand::Select) {
            return new self($subcommand, '', $rest);
        }
        $id = $rest[0] ?? '';
        if ($id === '' || str_starts_with($id, '-')) {
            throw new InvalidArgumentException($subcommand === Subcommand::Run
                ? 'Name a suite: php scripts/test.php run SUITE [ARGUMENTS]. php scripts/test.php list shows the suites.'
                : 'Name the entry: php scripts/test.php ' . $name . ' ID [ARGUMENTS].');
        }
        return new self($subcommand, $id, array_slice($rest, 1));
    }

    private static function help(string $argument): bool
    {
        return $argument === '--help' || $argument === '-h';
    }
}
