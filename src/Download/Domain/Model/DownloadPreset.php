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
    public const int NAME_LENGTH = 64;

    private function __construct(
        private DownloadPresetState $state,
    ) {
    }

    /** @throws InvalidArgumentException when the name is blank or longer than NAME_LENGTH */
    public static function create(Uuid $userId, PublicId $devicePublicId, string $name, PresetChoices $choices, bool $isDefault): self
    {
        $now = new DateTimeImmutable();

        return new self(new DownloadPresetState(
            id: new Uuid(),
            publicId: new PublicId(),
            userId: $userId,
            devicePublicId: $devicePublicId,
            name: self::name($name),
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

    /** @throws InvalidArgumentException when the name is blank or longer than NAME_LENGTH */
    public function rename(string $name): void
    {
        $this->state->name = self::name($name);
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** Makes this the device's default preset; the caller unmarks the device's previous default first. */
    public function markDefault(): void
    {
        $this->state->isDefault = true;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function unmarkDefault(): void
    {
        $this->state->isDefault = false;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    private static function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_LENGTH) {
            throw new InvalidArgumentException(sprintf('A preset\'s name has 1 to %d characters.', self::NAME_LENGTH));
        }

        return $name;
    }
}
