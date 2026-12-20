<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;

/** Sets or removes the app-specific password the Subsonic API uses for salt+token authentication. */
interface SubsonicCredentialAdministrationInterface
{
    /**
     * @return array{userId: Uuid, email: string}
     *
     * @throws InvalidInputException when the password or identifier is invalid
     * @throws NotFoundException when no account matches the identifier
     */
    public function setPassword(string $identifier, string $password): array;

    /**
     * @return array{userId: Uuid, email: string, removed: bool}
     *
     * @throws NotFoundException when no account matches the identifier
     */
    public function clearPassword(string $identifier): array;
}
