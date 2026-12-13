<?php

declare(strict_types=1);

namespace App\Party\Interface\Console;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;

/**
 * How the app:party:* commands read the public IDs they are given and print the fields of a party
 * as the admin API returns it. Names and titles are stored text: pass what these return through
 * TerminalText before the console formatter renders it.
 */
final class PartyConsoleText
{
    private function __construct()
    {
    }

    /**
     * @param string $label what the value identifies, such as "The party ID", as the error message names it
     *
     * @throws InvalidInputException when the value is not a public ID
     */
    public static function publicId(mixed $value, string $label): PublicId
    {
        try {
            return PublicId::fromString(is_string($value) ? $value : '');
        } catch (\InvalidArgumentException $error) {
            throw new InvalidInputException(sprintf('%s must be a public ID.', $label), previous: $error);
        }
    }

    /** Seconds as hours, minutes and seconds, such as 1:02:03. */
    public static function duration(int $seconds): string
    {
        return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    /**
     * The current item's title, with its artist or series after a dash, or "-" without an item.
     *
     * @param ?array<string, mixed> $item the `currentItem` of the party
     */
    public static function item(?array $item): string
    {
        if ($item === null) {
            return '-';
        }

        $subtitle = is_string($item['subtitle'] ?? null) ? ' - ' . $item['subtitle'] : '';

        return $item['title'] . $subtitle;
    }

    /**
     * When the party ended, followed by "by an administrator" when one ended it, or "-" while it runs.
     *
     * @param array<string, mixed> $party the party as PartyOverviewResource returns it
     */
    public static function ended(array $party): string
    {
        if ($party['endedAt'] === null) {
            return '-';
        }

        return $party['endedAt'] . ($party['endedByAdministrator'] === true ? ' by an administrator' : '');
    }

    /**
     * The host's name with their public ID, or "-" while nobody hosts the party.
     *
     * @param array<string, mixed> $party the party as PartyOverviewResource returns it
     */
    public static function host(array $party): string
    {
        return $party['hostUserId'] === null ? '-' : sprintf('%s (%s)', $party['hostName'], $party['hostUserId']);
    }

    /**
     * The party room's name with its public ID, or "-" for a party outside any room.
     *
     * @param array<string, mixed> $party the party as PartyOverviewResource returns it
     */
    public static function room(array $party): string
    {
        return $party['roomId'] === null ? '-' : sprintf('%s (%s)', $party['roomName'], $party['roomId']);
    }
}
