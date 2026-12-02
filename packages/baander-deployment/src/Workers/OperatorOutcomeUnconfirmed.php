<?php

declare(strict_types=1);

namespace Baander\Deployment\Workers;

/** The operator container ran, but its reply did not confirm the action's outcome. */
final class OperatorOutcomeUnconfirmed extends \RuntimeException {}
