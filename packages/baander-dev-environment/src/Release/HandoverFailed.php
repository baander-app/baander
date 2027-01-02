<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Release;

/** No code took the handover of a release. This controller is at fault, or the release's own code. */
final class HandoverFailed extends ReleaseNotTried
{
    /** @param bool $started whether the release's code was started and ended without accepting the handover */
    public function __construct(string $message, public readonly bool $started = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
