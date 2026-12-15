<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Closure;
use RuntimeException;

/**
 * Finds the green base: the newest successful `ci.yaml` run on master whose commit is an
 * ancestor of the commit under test. A run that is not green, is the current run, finished after
 * the cut-off, or whose commit the checkout lacks or does not contain is passed over for the next
 * older one. The search reads a fixed number of pages and gives up after them.
 */
final readonly class GreenBase
{
    public const int PAGES = 4;

    /**
     * @param Closure(int):list<CiRun> $page one page of candidate runs, newest first, from page 1
     * @param Closure(string,string):bool $contains whether the second commit contains the first
     */
    public function __construct(private Closure $page, private Closure $contains, private int $pages = self::PAGES) {}

    /**
     * @param string $head the commit under test
     * @param string|null $current the current run's id, never its own base
     * @param int|null $finishedBy Unix time a base must have finished by, for a replay
     */
    public function find(string $head, ?string $current = null, ?int $finishedBy = null): BaseVerdict
    {
        $passed = [];
        for ($number = 1; $number <= $this->pages; $number++) {
            try {
                $runs = ($this->page)($number);
            } catch (RuntimeException $error) {
                return BaseVerdict::none('the runs API failed: ' . $error->getMessage(), $passed);
            }
            foreach ($runs as $run) {
                if (!$run->green() || $run->id === $current || ($finishedBy !== null && $run->updated > $finishedBy)) {
                    continue;
                }
                if (($this->contains)($run->sha, $head)) {
                    return BaseVerdict::found($run, $passed);
                }
                $passed[] = $run->describe() . ' is not an ancestor of ' . substr($head, 0, 12) . ' in this checkout';
            }
            if ($runs === []) {
                break;
            }
        }
        return BaseVerdict::none('no successful master run read is an ancestor of ' . substr($head, 0, 12), $passed);
    }
}
