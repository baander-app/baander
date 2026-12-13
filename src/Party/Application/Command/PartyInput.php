<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Party\Application\DTO\PartyMediaReference;
use App\Party\Domain\ValueObject\PartyAction;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\SyncHealth;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;

/** The checks party commands make on what a client sends, so HTTP and the socket refuse the same input alike. */
final class PartyInput
{
    /** Longest device ID a client may name its player with. */
    public const int MAX_DEVICE_LENGTH = 128;

    public static function device(string $device): string
    {
        return $device !== '' && strlen($device) <= self::MAX_DEVICE_LENGTH
            ? $device
            : throw new InvalidInputException(sprintf('A device ID is 1 to %d characters.', self::MAX_DEVICE_LENGTH));
    }

    public static function position(?float $position): ?float
    {
        return $position === null || (is_finite($position) && $position >= 0.0)
            ? $position
            : throw new InvalidInputException('A position is a finite number of seconds from the start.');
    }

    public static function drift(?float $drift): ?float
    {
        return $drift === null || is_finite($drift)
            ? $drift
            : throw new InvalidInputException('A drift is a finite number of seconds.');
    }

    public static function requestId(string $requestId): Uuid
    {
        try {
            return Uuid::fromString($requestId);
        } catch (InvalidArgumentException) {
            throw new InvalidInputException('A request ID is a UUID.');
        }
    }

    public static function action(string $action): PartyAction
    {
        return PartyAction::tryFrom($action) ?? throw new InvalidInputException(sprintf('"%s" is no party action.', $action));
    }

    public static function health(string $health): SyncHealth
    {
        return SyncHealth::tryFrom($health) ?? throw new InvalidInputException('A sync health is in_sync, catching_up, buffering or no_stream.');
    }

    public static function kind(string $kind): PartyKind
    {
        return PartyKind::tryFrom($kind) ?? throw new InvalidInputException('A party is a watch_party or a jam.');
    }

    /** A watch party plays videos and episodes, a jam songs and albums. */
    public static function requireKind(PartyKind $kind, PartyMediaReference $reference): PartyMediaReference
    {
        return $kind->plays($reference->type->mediaKind())
            ? $reference
            : throw new InvalidInputException(match ($kind) {
                PartyKind::WatchParty => 'A watch party plays videos and episodes only.',
                PartyKind::Jam => 'A jam plays songs and albums only.',
            });
    }

    public static function item(?string $item): ?PublicId
    {
        try {
            return $item === null ? null : PublicId::fromString($item);
        } catch (InvalidArgumentException) {
            throw new InvalidInputException('An item ID is a party item\'s public ID.');
        }
    }
}
