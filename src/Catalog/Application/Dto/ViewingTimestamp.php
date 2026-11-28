<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

final class ViewingTimestamp
{
    public static function format(DateTimeInterface|string $value): string
    {
        $instant = is_string($value) ? new DateTimeImmutable($value) : DateTimeImmutable::createFromInterface($value);

        return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');
    }
}
