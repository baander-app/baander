<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Release;

/** What became of the parts of a serving release that had ended. */
enum RepairOutcome
{
    /** They run again. */
    case Repaired;
    /** They ended again soon after the last repair; the next one is due later, and the site is up. */
    case Waits;
    /** They cannot start beside the rest, so the whole release has to. */
    case NeedsWholeRelease;
}
