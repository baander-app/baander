<?php

declare(strict_types=1);

namespace App\Auth\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A key a member made for one music app, which signs that app in to the Subsonic-compatible API.
 *
 * The hash finds the key an app presents. The sealed copy answers the protocol's salted mode, and a
 * key counts only while it opens, so a new encryption key ends every app key.
 */
final readonly class AppKey
{
    public function __construct(
        public Uuid $id,
        public PublicId $publicId,
        public Uuid $userId,
        public string $name,
        public string $hash,
        public string $ciphertext,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $lastUsedAt = null,
    ) {
    }

    public static function create(Uuid $userId, string $name, string $hash, string $ciphertext, DateTimeImmutable $now): self
    {
        return new self(new Uuid(), new PublicId(), $userId, $name, $hash, $ciphertext, $now);
    }
}
