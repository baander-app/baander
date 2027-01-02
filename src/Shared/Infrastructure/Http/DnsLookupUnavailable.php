<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

/** A lookup that says nothing about the name: too many ran at once, or it did not end in time. */
final class DnsLookupUnavailable extends \RuntimeException
{
}
