<?php

declare(strict_types=1);

namespace App\Activity\Interface\Request;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\Shared\Interface\Request\QueryParameters;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\InputBag;

/** The time a player observed what it reports, read with one set of rules for every report of viewing and listening. */
final class ReportTime
{
    /** @param string $field the member of the request that holds the time */
    public static function parse(string $time, string $field = 'reportedAt'): DateTimeImmutable
    {
        try {
            return QueryParameters::optionalDateTime(new InputBag([$field => $time]), $field)
                ?? throw new InvalidInputException('A report time is required.');
        } catch (InvalidQueryParameter $error) {
            throw new InvalidInputException('The report time must be an RFC 3339 instant with a timezone.', [$field => [$error->getMessage()]], $error);
        }
    }
}
