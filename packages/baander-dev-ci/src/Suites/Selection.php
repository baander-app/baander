<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

/** Which selectable CI check jobs a run starts, and why. */
final readonly class Selection
{
    private const int SHOWN_PATHS = 3;

    /**
     * @param list<CheckRecord> $records
     * @param array<string,list<string>> $selected each selected job with the changed paths that
     *        selected it; empty lists when every job runs
     */
    private function __construct(public string $reason, public bool $everything, private array $records, private array $selected) {}

    /** @param list<CheckRecord> $records */
    public static function everything(array $records, string $reason): self
    {
        return new self('Every check runs: ' . rtrim($reason, '.') . '.', true, $records, array_fill_keys(self::jobs($records), []));
    }

    /**
     * @param list<CheckRecord> $records
     * @param array<string,list<string>> $selected
     */
    public static function chosen(array $records, array $selected, string $reason): self
    {
        return new self($reason, false, $records, $selected);
    }

    public function runs(string $job): bool
    {
        return array_key_exists($job, $this->selected);
    }

    /** @return array<string,'run'|'skip'> every selectable job, in catalog order */
    public function outputs(): array
    {
        $outputs = [];
        foreach (self::jobs($this->records) as $job) {
            $outputs[$job] = $this->runs($job) ? 'run' : 'skip';
        }
        return $outputs;
    }

    /** @return list<string> the reason, then one line per record of jobs that share a decision */
    public function describe(): array
    {
        $lines = [$this->reason];
        foreach ($this->records as $record) {
            $paths = $this->selected[$record->jobs[0]] ?? null;
            $lines[] = '  ' . implode(', ', $record->jobs) . ': '
                . ($paths === null ? 'skip' : 'run' . ($paths === [] ? '' : ', changed ' . self::paths($paths)))
                . ' (' . $record->summary . ')';
        }
        return $lines;
    }

    /** @param list<string> $paths */
    public static function paths(array $paths): string
    {
        $shown = implode(', ', array_slice($paths, 0, self::SHOWN_PATHS));
        $more = count($paths) - self::SHOWN_PATHS;
        return $more > 0 ? $shown . ' and ' . $more . ' more' : $shown;
    }

    /**
     * @param list<CheckRecord> $records
     * @return list<string>
     */
    private static function jobs(array $records): array
    {
        return array_merge(...array_map(static fn(CheckRecord $record): array => $record->jobs, $records));
    }
}
