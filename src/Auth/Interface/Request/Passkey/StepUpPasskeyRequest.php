<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\Passkey;

use App\Auth\Application\DTO\PasskeyStepUp;
use App\Auth\Application\DTO\PasswordStepUp;
use App\Auth\Application\DTO\StepUpProof;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * A passkey assertion that confirms a sensitive change in place of the current password and
 * TOTP code. A request that carries one carries neither of those.
 */
#[OA\Schema(
    description: 'A passkey assertion that confirms the change in place of `currentPassword` and `totpCode`, which must then be left out',
    type: 'object',
    properties: [
        'challengeKey' => new OA\Schema(
            description: 'Key returned by /api/auth/passkey/step-up/options',
            type: 'string',
            maxLength: 255,
            example: 'challenge-key-abc123',
            default: '',
        ),
        'response' => new OA\Schema(
            description: 'WebAuthn assertion from navigator.credentials.get()',
            type: 'object',
        ),
    ],
    required: ['challengeKey', 'response'],
    component: 'StepUpPasskeyRequest',
)]
final readonly class StepUpPasskeyRequest
{
    public const string ONE_PROOF = 'Give the current password or a passkey, not both.';

    public const string CURRENT_PASSWORD = 'The current password; needed unless `passkey` is given';

    public const string TOTP_CODE = 'A current TOTP code; needed with `currentPassword` when TOTP is on';

    /**
     * The 503 of every route that takes a step-up. A passkey assertion is spent before it is
     * checked, so the answer sends the client back for new options rather than to resend it.
     */
    public const string UNAVAILABLE = 'A service the request needs did not answer, for example the passkey challenge store or the step-up attempt limiter, and nothing changed. Send the request again after the Retry-After delay; a passkey assertion may already have spent its challenge, so sign a new one from `POST /api/auth/passkey/step-up/options` first.';

    /** @param array<string, mixed> $response */
    public function __construct(
        #[NotBlank(message: 'challengeKey is required.')]
        #[Length(max: 255)]
        public string $challengeKey = '',
        #[NotBlank(message: 'response is required.')]
        public array $response = [],
    ) {
    }

    public function proof(): PasskeyStepUp
    {
        return new PasskeyStepUp($this->challengeKey, $this->response);
    }

    /** The proof a step-up request carries: its passkey assertion, or else its password and code. */
    public static function stepUpOf(?self $passkey, string $currentPassword, ?string $totpCode = null): StepUpProof
    {
        return $passkey?->proof() ?? new PasswordStepUp($currentPassword, $totpCode);
    }
}
