<?php

declare(strict_types=1);

namespace Baander\DevCi\Migrations;

use Baander\DevCi\Suites\GitHistory;

/**
 * A migration that lands sorts after every one on the branch it lands on: an installation that
 * has applied a later one refuses the release.
 */
final readonly class MigrationOrder
{
    private const string DIRECTORY = 'migrations';

    public function __construct(private GitHistory $history) {}

    /**
     * The migrations of the working tree that $base lacks and that sort before its latest one.
     *
     * @return array{latest: ?string, early: list<string>}
     */
    public function check(string $base): array
    {
        $landed = self::versions($this->history->files($base, self::DIRECTORY));
        $latest = $landed === [] ? null : max($landed);
        $added = array_diff(self::versions($this->history->changed($base)), $landed);

        return [
            'latest' => $latest,
            'early' => array_filter($added, static fn(string $version): bool => $latest !== null && $version < $latest) |> array_values(...),
        ];
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private static function versions(array $paths): array
    {
        return array_filter($paths, static fn(string $path): bool => preg_match('~^' . self::DIRECTORY . '/Version\d{14}\.php$~D', $path) === 1)
            |> (static fn(array $migrations): array => array_map(static fn(string $path): string => basename($path, '.php'), $migrations))
            |> array_values(...);
    }
}
