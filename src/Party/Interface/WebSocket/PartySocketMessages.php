<?php

declare(strict_types=1);

namespace App\Party\Interface\WebSocket;

use App\Party\Application\Command\PartyInput;
use App\Party\Application\Command\ReportPartyPlaybackCommand;
use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\Command\SteerPartyCommand;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Port\PartyClockPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Interface\Resource\PartySessionResource;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Port\PartySocketInterface;
use App\Shared\Domain\Model\Uuid;
use Closure;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The party messages of the application WebSocket, run through the same commands as the party
 * playback routes. A `party.state` answer carries the party as `party` in the shape the party
 * read answers with over HTTP to its recipient, and for a command its `requestId` and the
 * `revision` it produced.
 */
final readonly class PartySocketMessages implements PartySocketInterface
{
    public function __construct(
        private MessageBusInterface $commandBus,
        private PartyPublicIdentityPortInterface $identities,
        private PartyClockPortInterface $clock,
    ) {
    }

    public function validate(string $type, array $payload): void
    {
        $this->command($type, $payload);
    }

    public function run(Uuid $userId, Uuid $sessionId, string $type, array $payload): array
    {
        $command = $this->command($type, $payload)($userId, $sessionId)
            ?? throw new InvalidInputException(sprintf('%s is not run as a party message.', $type));
        $result = $this->dispatch($command);
        $state = $this->messages($result)($userId);

        return $command instanceof SteerPartyCommand
            ? [...$state, 'requestId' => $command->requestId->toString(), 'revision' => $result->commandRevision]
            : $state;
    }

    public function state(Uuid $sessionId): Closure
    {
        return $this->dispatch(new SettlePartyCommand($sessionId)) |> $this->messages(...);
    }

    public function time(): string
    {
        return PartySessionResource::instant($this->clock->now()) ?? throw new \LogicException('The party clock answered no instant.');
    }

    /**
     * The command a message asks for, built once the member and party are known. Building it
     * here once with placeholder IDs runs the command's own checks, so a malformed message is
     * refused before the party is looked up. `party.join` builds none: the controller
     * dispatches the join itself.
     *
     * @param array<array-key, mixed> $payload
     *
     * @return Closure(Uuid, Uuid): ?object
     *
     * @throws InvalidInputException naming what is malformed
     */
    private function command(string $type, array $payload): Closure
    {
        $build = match ($type) {
            'party.join' => self::join($payload),
            'party.command' => self::steer($payload),
            'party.step' => static fn (Uuid $userId, Uuid $sessionId): SteerPartyCommand => SteerPartyCommand::stepOut($sessionId, $userId, self::text($payload, 'requestId')),
            'party.return' => static fn (Uuid $userId, Uuid $sessionId): SteerPartyCommand => SteerPartyCommand::returnToParty($sessionId, $userId, self::text($payload, 'requestId')),
            'party.report' => self::report($payload),
            default => throw new InvalidInputException(sprintf('Not a party message: "%s"', $type)),
        };
        $build(Uuid::v4(), Uuid::v4());

        return $build;
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return Closure(Uuid, Uuid): null
     */
    private static function join(array $payload): Closure
    {
        $device = $payload['deviceId'] ?? null;
        if ($device !== null) {
            PartyInput::device(is_string($device) ? $device : throw new InvalidInputException('"deviceId" must be a string.'));
        }

        return static fn (): null => null;
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return Closure(Uuid, Uuid): SteerPartyCommand
     */
    private static function steer(array $payload): Closure
    {
        $requestId = self::text($payload, 'requestId');
        $action = self::text($payload, 'action');
        $position = self::number($payload, 'position');
        $enabled = $payload['enabled'] ?? null;
        if ($enabled !== null && !is_bool($enabled)) {
            throw new InvalidInputException('"enabled" must be true or false.');
        }

        return static function (Uuid $userId, Uuid $sessionId) use ($requestId, $action, $position, $enabled): SteerPartyCommand {
            $command = SteerPartyCommand::fromInput($sessionId, $userId, $requestId, $action, $position, $enabled);

            return $command->steersPlayback()
                ? $command
                : throw new InvalidInputException('party.command steers playback; stepping out and back are party.step and party.return.');
        };
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return Closure(Uuid, Uuid): ReportPartyPlaybackCommand
     */
    private static function report(array $payload): Closure
    {
        $device = self::text($payload, 'deviceId');
        $item = $payload['itemId'] ?? null;
        if ($item !== null && !is_string($item)) {
            throw new InvalidInputException('"itemId" must be a party item\'s public ID.');
        }
        $health = self::text($payload, 'health');
        $position = self::number($payload, 'position');
        $drift = self::number($payload, 'drift');
        $loaded = self::flag($payload, 'loaded');
        $ended = self::flag($payload, 'ended');

        return static fn (Uuid $userId, Uuid $sessionId): ReportPartyPlaybackCommand => ReportPartyPlaybackCommand::fromInput(
            $sessionId,
            $userId,
            $device,
            $item,
            $health,
            $position,
            $drift,
            $loaded,
            $ended,
        );
    }

    /** @return PartyTurnResult<mixed> */
    private function dispatch(object $command): PartyTurnResult
    {
        $result = $this->commandBus->dispatch($command)->last(HandledStamp::class)?->getResult();

        return $result instanceof PartyTurnResult ? $result : throw new \UnexpectedValueException('The party handler answered no turn.');
    }

    /**
     * The party the turn left, read once, as a `party.state` message for each recipient.
     *
     * @param PartyTurnResult<mixed> $result
     *
     * @return Closure(Uuid): array<string, mixed> the message for the recipient with the user ID
     */
    private function messages(PartyTurnResult $result): Closure
    {
        $party = $this->identities->session($result->session, $result->observedAt, $result->members);
        $sessionId = $result->session->getPublicId()->toString();

        return static fn (Uuid $recipient): array => [
            'type' => 'party.state',
            'sessionId' => $sessionId,
            'party' => PartySessionResource::from($party->seenBy($recipient)),
        ];
    }

    /** @param array<array-key, mixed> $payload */
    private static function text(array $payload, string $field): string
    {
        $value = $payload[$field] ?? null;

        return is_string($value) ? $value : throw new InvalidInputException(sprintf('"%s" must be a string.', $field));
    }

    /** @param array<array-key, mixed> $payload */
    private static function number(array $payload, string $field): ?float
    {
        $value = $payload[$field] ?? null;

        return match (true) {
            $value === null => null,
            is_int($value), is_float($value) => (float) $value,
            default => throw new InvalidInputException(sprintf('"%s" must be a number.', $field)),
        };
    }

    /** @param array<array-key, mixed> $payload */
    private static function flag(array $payload, string $field): bool
    {
        $value = $payload[$field] ?? false;

        return is_bool($value) ? $value : throw new InvalidInputException(sprintf('"%s" must be true or false.', $field));
    }
}
