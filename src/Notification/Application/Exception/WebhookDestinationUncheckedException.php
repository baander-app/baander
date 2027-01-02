<?php

declare(strict_types=1);

namespace App\Notification\Application\Exception;

/** The address of a webhook could not be looked up, which is no verdict on it. */
final class WebhookDestinationUncheckedException extends \RuntimeException
{
}
