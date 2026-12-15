<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Configuration\Sources\JsonDocument;
use Baander\Configuration\Suites\SuiteFile;
use InvalidArgumentException;

/**
 * The catalog's selection data and the rules that turn changed paths into the CI check jobs a
 * run starts. In order: a run with a reason to run everything (a scheduled or manual run, no
 * usable base) runs everything; a changed shared input runs everything; ignored paths are
 * dropped; a remaining path no record claims runs everything; otherwise a job runs when its
 * record claims a changed path. The jobs listed as always running are never selectable.
 */
final readonly class CheckSelection
{
    private const string JOB = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';

    /**
     * @param list<string> $always jobs every run starts
     * @param list<PathGlob> $shared paths whose change can affect every job
     * @param list<PathGlob> $ignored paths no job reads; equal to the workflow's `paths-ignore`
     * @param list<CheckRecord> $records
     */
    private function __construct(public array $always, private array $shared, private array $ignored, public array $records) {}

    public static function fromFile(SuiteFile $file): self
    {
        $selection = $file->document['selection'] ?? null;
        if (!is_array($selection) || array_is_list($selection)) {
            throw new InvalidArgumentException('The test suite catalog needs a selection object.');
        }
        JsonDocument::keys($selection, ['always', 'shared', 'ignored', 'checks'], 'the catalog\'s selection');
        $always = self::names($selection['always'] ?? null, 'always');
        $records = [];
        $selectable = [];
        foreach (self::list($selection['checks'] ?? null, 'checks') as $position => $check) {
            $record = self::record($check, $position + 1);
            $repeated = array_intersect($record->jobs, [...$always, ...$selectable]);
            if ($repeated !== []) {
                throw new InvalidArgumentException('Selection names job ' . implode(', ', $repeated) . ' twice.');
            }
            $selectable = [...$selectable, ...$record->jobs];
            $records[] = $record;
        }
        foreach ($file->entries as $id => $entry) {
            $unknown = array_diff($entry['ci'] ?? [], $selectable, $always);
            if ($unknown !== []) {
                throw new InvalidArgumentException('Test suite ' . $id . ' names CI job ' . implode(', ', $unknown) . ', which the selection does not list.');
            }
        }
        return new self(
            $always,
            self::globs($selection['shared'] ?? null, 'shared'),
            self::globs($selection['ignored'] ?? null, 'ignored'),
            $records,
        );
    }

    /** @return list<string> the selectable jobs, in catalog order */
    public function jobs(): array
    {
        return array_merge(...array_map(static fn(CheckRecord $record): array => $record->jobs, $this->records));
    }

    /** @return list<string> the ignored patterns, as the workflow's `paths-ignore` lists them */
    public function ignored(): array
    {
        return array_map(static fn(PathGlob $glob): string => $glob->pattern, $this->ignored);
    }

    /**
     * @param list<string> $changed repository paths changed since the base
     * @param string|null $everything why every job runs regardless of the paths, or null
     */
    public function select(array $changed, ?string $everything = null): Selection
    {
        if ($everything !== null) {
            return Selection::everything($this->records, $everything);
        }
        $shared = self::matching($changed, $this->shared);
        if ($shared !== []) {
            return Selection::everything($this->records, 'shared input changed: ' . Selection::paths($shared));
        }
        $read = array_values(array_diff($changed, self::matching($changed, $this->ignored)));
        $unclaimed = array_values(array_filter(
            $read,
            fn(string $path): bool => !array_any($this->records, static fn(CheckRecord $record): bool => $record->claims($path)),
        ));
        if ($unclaimed !== []) {
            return Selection::everything($this->records, 'no job claims ' . Selection::paths($unclaimed));
        }
        $selected = [];
        foreach ($this->records as $record) {
            $paths = array_values(array_filter($read, $record->claims(...)));
            if ($paths !== []) {
                $selected = [...$selected, ...array_fill_keys($record->jobs, $paths)];
            }
        }
        return Selection::chosen($this->records, $selected, match (true) {
            $changed === [] => 'No path changed since the base, so no check runs.',
            $read === [] => 'Only ignored paths changed (' . Selection::paths($changed) . '), so no check runs.',
            default => count($read) . ' changed ' . (count($read) === 1 ? 'path selects' : 'paths select') . ' the jobs that claim them.',
        });
    }

    /**
     * @param list<string> $paths
     * @param list<PathGlob> $globs
     * @return list<string>
     */
    private static function matching(array $paths, array $globs): array
    {
        return array_values(array_filter(
            $paths,
            static fn(string $path): bool => array_any($globs, static fn(PathGlob $glob): bool => $glob->matches($path)),
        ));
    }

    private static function record(mixed $check, int $position): CheckRecord
    {
        $where = 'check ' . $position;
        if (!is_array($check) || array_is_list($check)) {
            throw new InvalidArgumentException('Selection ' . $where . ' must be an object.');
        }
        JsonDocument::keys($check, ['summary', 'jobs', 'claims', 'exclusions'], 'selection ' . $where);
        $summary = $check['summary'] ?? null;
        if (!is_string($summary) || trim($summary) === '') {
            throw new InvalidArgumentException('Selection ' . $where . ' needs a summary.');
        }
        $jobs = self::names($check['jobs'] ?? null, $where . ' jobs');
        $claims = self::globs($check['claims'] ?? null, $where . ' claims');
        if ($jobs === [] || $claims === []) {
            throw new InvalidArgumentException('Selection ' . $where . ' needs jobs and claims.');
        }
        return new CheckRecord($summary, $jobs, $claims, self::globs($check['exclusions'] ?? [], $where . ' exclusions'));
    }

    /** @return list<string> */
    private static function names(mixed $jobs, string $field): array
    {
        $names = array_map(
            static fn(mixed $name): string => is_string($name) && preg_match(self::JOB, $name) === 1
                ? $name
                : throw new InvalidArgumentException('Selection ' . $field . ': invalid job name ' . (is_string($name) ? $name : get_debug_type($name)) . '.'),
            self::list($jobs, $field),
        );
        if (count(array_unique($names)) !== count($names)) {
            throw new InvalidArgumentException('Selection ' . $field . ' names a job twice.');
        }
        return $names;
    }

    /** @return list<PathGlob> */
    private static function globs(mixed $patterns, string $field): array
    {
        return array_map(static function (mixed $pattern) use ($field): PathGlob {
            if (!is_string($pattern)) {
                throw new InvalidArgumentException('Selection ' . $field . ' must list path patterns.');
            }
            return new PathGlob($pattern);
        }, self::list($patterns, $field));
    }

    /** @return list<mixed> */
    private static function list(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('Selection ' . $field . ' must be a list.');
        }
        return $value;
    }
}
