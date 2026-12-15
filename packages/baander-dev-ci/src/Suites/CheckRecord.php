<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

/** CI check jobs that one set of path claims selects together, so they always share a decision. */
final readonly class CheckRecord
{
    /**
     * @param non-empty-list<string> $jobs workflow job ids
     * @param non-empty-list<PathGlob> $claims
     * @param list<PathGlob> $exclusions paths the claims cover that none of the jobs reads
     */
    public function __construct(public string $summary, public array $jobs, public array $claims, public array $exclusions) {}

    public function claims(string $path): bool
    {
        $matches = static fn(PathGlob $glob): bool => $glob->matches($path);
        return array_any($this->claims, $matches) && !array_any($this->exclusions, $matches);
    }
}
