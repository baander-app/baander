<?php

declare(strict_types=1);

namespace App\Auth\Domain\Repository;

use App\Auth\Domain\Model\User;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface UserRepositoryInterface
{
    /**
     * Persists the user. When the email address or password hash differs from the stored
     * one, the user's outstanding password reset token is removed: it was issued for the
     * old credentials. When the email address differs, the outstanding email verification
     * token is removed too. The user's deletion removes both.
     */
    public function save(User $user): void;

    public function delete(Uuid $id): void;

    public function findByEmail(Email $email): ?User;

    public function findByPublicId(PublicId $publicId): ?User;

    public function findByUuid(Uuid $uuid): ?User;

    public function existsWithEmail(Email $email): bool;

    /**
     * Takes the lock on an email address, which every account that is about to take the address
     * holds from before existsWithEmail() or findByEmail() until its transaction ends. Those reads
     * then see the account of a writer the lock waited for. A transaction that also locks its
     * user's row locks the row first.
     *
     * @throws \LogicException outside a transaction
     */
    public function lockEmail(Email $email): void;

    /**
     * @return list<User>
     */
    public function findAll(?string $roleFilter = null, ?bool $disabledFilter = null, int $limit = 50, int $offset = 0): array;

    public function count(?string $roleFilter = null, ?bool $disabledFilter = null): int;

    /**
     * Takes the lock that serializes deleting, disabling and demoting users, so a change that
     * can take an enabled super admin away waits for another one to commit or roll back.
     * Requires an open transaction; the lock holds until it ends.
     *
     * @throws \LogicException outside a transaction
     */
    public function lockSuperAdminRemovals(): void;

    /**
     * The ID of the install's only enabled super admin, or null when it has none or several.
     * Read after lockSuperAdminRemovals() in the same transaction, it reflects every removal
     * that committed while the lock waited.
     */
    public function soleEnabledSuperAdmin(): ?Uuid;

    /**
     * Upgrades the hash if it still matches the one verified at login, in one statement, so a
     * password changed meanwhile is kept. Issuance calls it under the credential epoch lock. A
     * hash upgrade preserves the credentials and reset links.
     */
    public function upgradePasswordHash(Uuid $id, string $verifiedHash, string $replacementHash): void;

    /**
     * Spends a TOTP time step: records it as the user's last used step when it is later than
     * the recorded one, in one conditional statement. Returns false when that step or a later
     * one was already spent, so each code is accepted once, also by concurrent requests.
     */
    public function spendTotpStep(Uuid $id, int $step): bool;

    /**
     * Forgets the user's last spent TOTP time step, for an operator's TOTP reset: a secret
     * enrolled afterwards starts with no step spent.
     */
    public function clearTotpStep(Uuid $id): void;

    /**
     * Locks the user's row FOR NO KEY UPDATE and returns the credential epoch as of the lock,
     * so a password change that committed while the lock waited is seen. Null when the user does not exist. Requires an open transaction; the
     * lock holds until it ends.
     */
    public function lockCredentialEpoch(Uuid $id): ?int;

    /**
     * Locks the user's row as lockCredentialEpoch() does and loads the user as of the lock, also
     * when this unit of work loaded it earlier. A change saved from this copy keeps a disable or
     * role change that committed while the lock waited, and later ones wait for the transaction.
     * Null when the user does not exist. Requires an open transaction; the lock holds until it ends.
     */
    public function lockAndFind(Uuid $id): ?User;

    /**
     * Increments the user's credential epoch in one statement and returns the new value. The
     * row stays locked until the transaction ends, so issuance waiting on it sees the change.
     */
    public function advanceCredentialEpoch(Uuid $id): int;

    /** Disables the account for good and marks it as being deleted, inside the transaction that holds its row. */
    public function beginDeletion(Uuid $id): void;

    /** Says that somebody works on the deletion of the account, so that takeUpDeletion() leaves it alone. */
    public function keepDeletion(Uuid $id): void;

    /**
     * Takes the account whose deletion has shown no sign of life for the longest time, as keepDeletion() does. Two
     * callers get two accounts.
     *
     * @param int $idleSeconds how long ago the last sign of life has to be
     */
    public function takeUpDeletion(int $idleSeconds): ?User;

    /**
     * The public IDs of the enabled guest accounts whose expiry is at or before the given time,
     * the longest expired first.
     *
     * @return list<PublicId>
     */
    public function findExpiredGuestPublicIds(\DateTimeImmutable $at): array;
}
