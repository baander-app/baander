<?php

declare(strict_types=1);

namespace App\Auth\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * The reversible password the Subsonic-compatible API checks salt+token requests against.
 * Account login hashes cannot answer a Subsonic salt challenge, so this credential is
 * separate from the account password and sealed at rest.
 */
final class SubsonicCredential
{
    private function __construct(
        private readonly Uuid $id,
        private readonly Uuid $userId,
        private string $passwordCiphertext,
        private readonly DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
    ) {
    }

    public static function create(Uuid $userId, string $passwordCiphertext, DateTimeImmutable $now): self
    {
        return new self(new Uuid(), $userId, $passwordCiphertext, $now, $now);
    }

    public static function reconstitute(
        Uuid $id,
        Uuid $userId,
        string $passwordCiphertext,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self($id, $userId, $passwordCiphertext, $createdAt, $updatedAt);
    }

    public function replacePassword(string $passwordCiphertext, DateTimeImmutable $now): void
    {
        $this->passwordCiphertext = $passwordCiphertext;
        $this->updatedAt = $now;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUserId(): Uuid
    {
        return $this->userId;
    }

    public function getPasswordCiphertext(): string
    {
        return $this->passwordCiphertext;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
