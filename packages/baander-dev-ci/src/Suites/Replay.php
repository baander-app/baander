<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Closure;
use RuntimeException;

/**
 * Applies the selection rules to past master push runs on GitHub: each run against the green
 * base it would have found when it was created, its skipped jobs weighed by that run's own job
 * timings. Runs still in progress are left out; so is a run whose commits this checkout lacks.
 */
final readonly class Replay
{
    /** The most pages of green runs read while looking for one older than every replayed run. */
    private const int BASE_PAGES = 10;

    public function __construct(private ForgeRuns $runs, private GitHistory $history, private CheckSelection $selection) {}

    /** @param Closure(string):void $print receives one line at a time */
    public function run(int $count, Closure $print): void
    {
        $replayed = $this->completedPushes($count);
        if ($replayed === []) {
            throw new RuntimeException('GitHub lists no completed master push run of ci.yaml.');
        }
        $greens = array_map(static fn(CiRun $run): int => $run->created, $replayed) |> min(...) |> $this->greens(...);
        $saved = 0.0;
        $total = 0.0;
        $counted = 0;
        foreach ($replayed as $run) {
            if (!$this->history->contains($run->sha, $run->sha)) {
                $print('run ' . $run->id . ' at ' . substr($run->sha, 0, 12) . ': left out, this checkout lacks its commit');
                continue;
            }
            $finder = new GreenBase(static fn(int $page): array => $page === 1 ? $greens : [], $this->history->contains(...), 1);
            $base = $finder->find($run->sha, $run->id, $run->created);
            $selection = $base->run === null
                ? $this->selection->select([], 'no green base: ' . $base->reason)
                : $this->selection->select($this->history->changed($base->run->sha, $run->sha));
            $minutes = $this->runs->jobMinutes($run->id);
            $runTotal = 0.0;
            $runSaved = 0.0;
            $skipped = [];
            foreach ($selection->outputs() as $job => $output) {
                $runTotal += $minutes[$job] ?? 0.0;
                if ($output === 'skip') {
                    $runSaved += $minutes[$job] ?? 0.0;
                    $skipped[] = $job;
                }
            }
            $total += $runTotal;
            $saved += $runSaved;
            $counted++;
            $line = sprintf(
                'run %s at %s, base %s: skips %s; %.0f of %.0f check minutes. %s',
                $run->id,
                substr($run->sha, 0, 12),
                $base->run === null ? 'none' : substr($base->run->sha, 0, 12),
                $skipped === [] ? 'nothing' : implode(', ', $skipped),
                $runSaved,
                $runTotal,
                $selection->reason,
            );
            $print($line);
        }
        $print(sprintf(
            'Selection would have saved %.0f of %.0f check-job minutes (%.1f%%) over %d master push runs.',
            $saved,
            $total,
            $total > 0 ? 100 * $saved / $total : 0,
            $counted,
        ));
    }

    /** @return list<CiRun> the newest $count finished master push runs */
    private function completedPushes(int $count): array
    {
        $runs = [];
        $size = 100;
        for ($page = 1; count($runs) < $count && $page <= intdiv($count, $size) + 3; $page++) {
            $batch = $this->runs->pushes($page, $size);
            foreach ($batch as $run) {
                if ($run->finished && count($runs) < $count) {
                    $runs[] = $run;
                }
            }
            if (count($batch) < $size) {
                break;
            }
        }
        return $runs;
    }

    /** @return list<CiRun> green runs, newest first, back to one created before $oldest */
    private function greens(int $oldest): array
    {
        $greens = [];
        for ($page = 1; $page <= self::BASE_PAGES; $page++) {
            $batch = $this->runs->candidates($page);
            $greens = [...$greens, ...$batch];
            if ($batch === [] || min(array_map(static fn(CiRun $run): int => $run->created, $batch)) < $oldest) {
                break;
            }
        }
        return $greens;
    }
}
