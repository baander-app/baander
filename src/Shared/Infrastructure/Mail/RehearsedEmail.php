<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Mail;

use Symfony\Component\Mime\Email;

/**
 * An email that MailProcessTransport takes through everything but the mail server. Where a request answers the same
 * whether or not an address has an account, it stands for the one that nobody gets: the work of an email holds the
 * web worker for some milliseconds, which would tell the two apart.
 */
final class RehearsedEmail extends Email
{
}
