<?php

declare(strict_types=1);

namespace App\Auth\Application\Exception;

use App\Auth\Domain\Model\Passkey\Passkey;
use App\Auth\Domain\Model\User;
use App\Shared\Application\Exception\ConflictException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An account without a password signs in only with its passkeys, so it keeps the last one: a
 * guest set up with a passkey would otherwise be locked out until a super admin issued a new
 * setup link.
 */
final class LastSignInMethodException extends ConflictException implements TranslatableInterface
{
    public const string REASON = 'last_sign_in_method';

    /**
     * @param list<Passkey> $passkeys the account's passkeys as stored now
     *
     * @throws self when the account has no password and no passkey besides $removed
     */
    public static function unlessAnotherRemains(User $user, Passkey $removed, array $passkeys): void
    {
        $another = array_any($passkeys, static fn (Passkey $passkey): bool => !$passkey->getId()->equals($removed->getId()));
        if (!$user->hasPassword() && !$another) {
            throw new self('The account has no password and no other passkey, so it keeps this one.', ['reason' => self::REASON]);
        }
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.last_sign_in_method', [], 'auth', $locale);
    }
}
