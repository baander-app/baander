<?php

declare(strict_types=1);

namespace App\Auth\Interface\Resource;

use App\Auth\Domain\Model\User;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'The full profile of the account; GET /api/auth/me answers a delegated token with a narrower profile',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: 'Public identifier',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'name' => new OA\Schema(description: 'Display name', type: 'string'),
        'email' => new OA\Schema(
            description: 'Email address; null for a guest account set up without one',
            type: 'string',
            format: 'email',
            nullable: true,
        ),
        'emailVerifiedAt' => new OA\Schema(
            description: 'When the email was verified',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'roles' => new OA\Schema(
            description: 'Assigned roles',
            type: 'array',
            items: new OA\Schema(type: 'string'),
        ),
        'totpEnabled' => new OA\Schema(
            description: 'Whether TOTP is on, so a sensitive change needs a code',
            type: 'boolean',
        ),
        'hasPassword' => new OA\Schema(
            description: 'Whether the account holds a password; a guest set up with only a passkey has none, so a sensitive change needs the passkey',
            type: 'boolean',
        ),
        'guest' => new OA\Schema(description: 'Whether this is a guest account, which a super admin created for a friend', type: 'boolean'),
        'guestExpiresAt' => new OA\Schema(
            description: 'When the guest account is disabled; null for a member, or a guest account that never expires',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
        'pendingEmail' => new OA\Schema(
            description: 'The address an email change waits to confirm through the link sent to it',
            type: 'string',
            format: 'email',
            nullable: true,
        ),
    ],
    required: ['publicId', 'name', 'email', 'createdAt', 'roles', 'totpEnabled', 'hasPassword', 'guest', 'guestExpiresAt'],
    component: 'UserResource',
)]
final class UserResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof User);

        return [
            'publicId' => $source->getPublicId()->toString(),
            'name' => $source->getName(),
            'email' => $source->getEmail(),
            'emailVerifiedAt' => $source->getEmailVerifiedAt()?->format(\DateTimeInterface::ATOM),
            'createdAt' => $source->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'roles' => $source->getRoles(),
            'totpEnabled' => $source->hasTotp(),
            'hasPassword' => $source->hasPassword(),
            'guest' => $source->isGuest(),
            'guestExpiresAt' => $source->getGuestExpiresAt()?->format(\DateTimeInterface::ATOM),
            'pendingEmail' => $source->getPendingEmail(),
        ];
    }

    /**
     * The profile a delegated token reads: the email fields only with the email scope, and
     * never the roles, which a delegated token does not carry, the account's TOTP or password
     * state, an unconfirmed email change or whether it is a guest account.
     *
     * @param list<string> $scopes
     *
     * @return array<string, mixed>
     */
    public static function forDelegatedToken(User $user, array $scopes): array
    {
        $profile = self::from($user);
        unset($profile['roles'], $profile['totpEnabled'], $profile['hasPassword'], $profile['pendingEmail'], $profile['guest'], $profile['guestExpiresAt']);
        if (!in_array('email', $scopes, true)) {
            unset($profile['email'], $profile['emailVerifiedAt']);
        }

        return $profile;
    }

    /**
     * @deprecated Use from() instead. Kept for backward compatibility during migration.
     */
    /** @return array{publicId: string, name: string, email: string|null, emailVerifiedAt: string|null, createdAt: string, roles: array<array-key, string>, totpEnabled: bool, hasPassword: bool, guest: bool, guestExpiresAt: string|null, pendingEmail: string|null} */
    public static function fromDomain(User $user): array
    {
        return self::from($user);
    }
}
