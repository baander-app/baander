<?php

declare(strict_types=1);

namespace App\Activity\Application\Exception;

/**
 * The member a love or a rating is set for, or a play recorded for, has no account any more: its
 * deletion committed while the insert waited for the member's row. The request was authenticated as
 * an account that is gone.
 */
final class MemberGoneException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('The member\'s account was deleted.', 0, $previous);
    }
}
