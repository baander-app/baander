<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Application\Exception\PasskeyChallengeUnavailableException;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialCreationOptions;

/** Port for the WebAuthn registration ceremony. Implemented by PasskeyService in the infrastructure layer. */
interface PasskeyRegistrationInterface
{
    /**
     * Creation options for a new passkey of the user, stored under a fresh challenge key.
     *
     * @param string       $userId                The user's public ID, the passkey's user handle
     * @param string       $username              The account name the authenticator shows
     * @param list<string> $existingCredentialIds Base64url-encoded credential IDs to exclude
     *
     * @return array{challengeKey: string, options: array<string, mixed>}
     *
     * @throws PasskeyChallengeUnavailableException
     */
    public function createRegistrationOptions(string $userId, string $username, array $existingCredentialIds = []): array;

    /**
     * The creation options stored for the user under this key, spent by this call.
     *
     * @throws \RuntimeException If no such challenge is stored for this user
     * @throws PasskeyChallengeUnavailableException
     */
    public function consumeRegistrationChallenge(string $userId, string $challengeKey): PublicKeyCredentialCreationOptions;

    /**
     * Verify the authenticator's answer to the creation options.
     *
     * @param array<string, mixed> $response The JSON from navigator.credentials.create()
     *
     * @throws \Throwable when the answer does not verify
     */
    public function verifyRegistrationResponse(array $response, PublicKeyCredentialCreationOptions $expectedOptions): CredentialRecord;

    /**
     * The credential record's fields, as a passkey stores them.
     *
     * @return array<string, mixed>
     */
    public function credentialRecordToArray(CredentialRecord $record): array;
}
