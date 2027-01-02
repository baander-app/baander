<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Release;

use Baander\DevEnvironment\WorkflowError;

/** A release that was not tried, for a reason that lies outside it. The next check takes it again. */
class ReleaseNotTried extends WorkflowError {}
