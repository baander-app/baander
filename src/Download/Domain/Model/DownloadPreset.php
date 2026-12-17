<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A named set of download choices that a member keeps for one device and starts a download from
 * in one action. Its name is unique on the device, and one preset per device can be its default.
 */
final class DownloadPreset
{
    private function __construct(
        private DownloadPresetState $state,
    ) {
    }

    /** @throws InvalidArgumentException when the name is blank */
    public static function create(Uuid $userId, PublicId $devicePublicId, string $name, PresetChoices $choices, bool $isDefault): self
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A preset has a name.');
        }
        $now = new DateTimeImmutable();

        return new self(new DownloadPresetState(
            id: new Uuid(),
            publicId: new PublicId(),
            userId: $userId,
            devicePublicId: $devicePublicId,
            name: $name,
            choices: $choices,
            isDefault: $isDefault,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    /**
     * Reconstitute a DownloadPreset from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(DownloadPresetState $state): self
    {
        return new self($state);
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getUserId(): Uuid
    {
        return $this->state->userId;
    }

    public function getDevicePublicId(): PublicId
    {
        return $this->state->devicePublicId;
    }

    public function getName(): string
    {
        return $this->state->name;
    }

    public function getChoices(): PresetChoices
    {
        return $this->state->choices;
    }

    public function isDefault(): bool
    {
        return $this->state->isDefault;
    }

    public function getState(): DownloadPresetState
    {
        return $this->state;
    }
}
