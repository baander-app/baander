<?php

declare(strict_types=1);

namespace App\Shared\Application\Exception;

use Throwable;

/**
 * A fault of the server that decided nothing about the request. A caller that answers every other
 * failure as a refusal, such as a sign-in, lets this one through: ExceptionSubscriber answers it.
 */
interface ServerFault extends Throwable
{
}
