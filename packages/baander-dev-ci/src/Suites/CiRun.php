<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

/** One run of `ci.yaml` as either forge's runs API reports it. */
final readonly class CiRun
{
    private const array BASE_EVENTS = ['push', 'schedule', 'workflow_dispatch'];

    /**
     * @param bool $finished whether the run has finished, whatever its result
     * @param bool $succeeded whether the run finished green
     * @param bool $local whether the run is of this repository, not of a fork
     * @param int $created Unix time the run was created
     * @param int $updated Unix time the run last changed; for a finished run, when it finished
     */
    public function __construct(
        public string $id,
        public string $sha,
        public string $event,
        public string $branch,
        public bool $finished,
        public bool $succeeded,
        public bool $local,
        public int $created,
        public int $updated,
    ) {}

    /** Whether a green base may be this run: a successful push, scheduled or manual run of master here. */
    public function green(): bool
    {
        return $this->succeeded && $this->local && in_array($this->branch, ['master', 'refs/heads/master'], true)
            && in_array($this->event, self::BASE_EVENTS, true);
    }

    public function describe(): string
    {
        return 'run ' . $this->id . ' (' . $this->event . ') at ' . substr($this->sha, 0, 12);
    }
}
