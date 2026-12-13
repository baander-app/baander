<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;
use Closure;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

/**
 * The party messages of the application WebSocket, which the Party context answers. Each
 * answer is a message for the sending socket; the controller only checks who sent it and
 * whether they are a member of the party it names.
 */
interface PartySocketInterface
{
    /**
     * Checks a party message before the party it names is looked up, so a malformed message
     * gets the same answer whether or not the party exists.
     *
     * @param array<array-key, mixed> $payload
     *
     * @throws InvalidInputException naming what is malformed
     */
    public function validate(string $type, array $payload): void;

    /**
     * Runs a `party.command`, `party.step`, `party.return` or `party.report` from a member.
     *
     * @param array<array-key, mixed> $payload
     *
     * @return array<string, mixed> the `party.state` message for the sender: the party after the message, and for a command its request ID and the revision it produced
     *
     * @throws InvalidInputException  for a malformed message
     * @throws HandlerFailedException when the party refused the message; its cause carries the refusal
     */
    public function run(Uuid $userId, Uuid $sessionId, string $type, array $payload): array;

    /**
     * Reads the party as it stands now, once, for any number of recipients. A member's entry in the
     * party carries what only that member may see, so each recipient gets their own message.
     *
     * @return Closure(Uuid): array<string, mixed> the `party.state` message for the recipient with the user ID
     *
     * @throws HandlerFailedException when the party cannot be read
     */
    public function state(Uuid $sessionId): Closure;

    /** The party clock's instant now, in the format of the party state's `anchorAt`. */
    public function time(): string;
}
