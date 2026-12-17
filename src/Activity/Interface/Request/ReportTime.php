<?php

declare(strict_types=1);

namespace App\Activity\Interface\Request;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\Shared\Interface\Request\QueryParameters;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\InputBag;

/** The time a player observed what it reports, read with one set of rules for every viewing report. */
final class ReportTime
{
    public static function parse(string $reportedAt): DateTimeImmutable
    {
        try {
            return QueryParameters::optionalDateTime(new InputBag(['reportedAt' => $reportedAt]), 'reportedAt')
                ?? throw new InvalidInputException('A report time is required.');
        } catch (InvalidQueryParameter $error) {
            throw new InvalidInputException('The report time must be an RFC 3339 instant with a timezone.', ['reportedAt' => [$error->getMessage()]], $error);
        }
    }
}
