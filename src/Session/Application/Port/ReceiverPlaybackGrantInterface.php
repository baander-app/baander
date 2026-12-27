<?php

declare(strict_types=1);

namespace App\Session\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Issues and resolves revocable delivery capabilities for external receiver playback.
 *
 * A grant is scoped to one account, playback session, destination and media item. Delivery
 * resources validate the opaque token and consult the current session state; renewal and
 * revocation are account-authorized operations, never obtainable from a media URL.
 */
interface ReceiverPlaybackGrantInterface
{
    /**
     * Issue a grant for the current playback item on a destination, or for the title that the
     * session's open transfer starts there.
     *
     * @param array<string, mixed> $input destinationId, mediaKind, mediaPublicId, delivery and optional lifetimeSeconds
     * @return array{id:string,token:string,renewalToken:string,expiresAt:string,mediaKind:string,mediaPublicId:string,destinationId:string,delivery:array<string,mixed>}
     */
    public function issue(Uuid $owner, array $input): array;

    /**
     * Extend an active grant after rechecking session membership and library access.
     *
     * @return array{id:string,expiresAt:string,mediaKind:string,mediaPublicId:string,destinationId:string,delivery:array<string,mixed>}
     */
    public function renew(Uuid $owner, string $grantId): array;

    /**
     * Extend an active grant using its narrow receiver renewal token.
     *
     * @return array{id:string,expiresAt:string,mediaKind:string,mediaPublicId:string,destinationId:string,delivery:array<string,mixed>}
     */
    public function renewWithToken(string $grantId, #[\SensitiveParameter] string $renewalToken): array;

    public function revoke(Uuid $owner, string $grantId): void;

    /**
     * Resolve an opaque token to an active grant whose session still names its media and is not stopped,
     * or whose media an open transfer starts at the grant's destination.
     *
     * @return array<string, mixed>|null
     */
    public function resolve(string $token): ?array;

    public function revokeSession(Uuid $owner, string $sessionId): void;

    public function revokeDestination(Uuid $owner, string $destinationId): void;
}
