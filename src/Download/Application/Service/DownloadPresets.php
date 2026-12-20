<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Download\Application\Command\ChangeDownloadPresetCommand;
use App\Download\Application\Command\DeleteDownloadPresetCommand;
use App\Download\Application\Command\SaveDownloadPresetCommand;
use App\Download\Application\Exception\DownloadPresetNameTaken;
use App\Download\Domain\Model\DownloadPreset;
use App\Download\Domain\Repository\DownloadPresetRepositoryInterface;
use App\Session\Application\Port\DeviceOwnershipInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A member's download presets for each of their devices. A device's preset names are unique, and
 * at most one of its presets is its default: marking one unmarks the one before it in the same
 * transaction.
 *
 * Every write first takes the member's lock on the device's presets, so its name check and its
 * default see no concurrent write. A new preset is inserted unmarked before any other preset row
 * is written: its foreign keys lock the device and member rows first, in the order a device's or
 * an account's deletion locks them before cascading into the presets.
 */
final readonly class DownloadPresets
{
    public const int NAME_LENGTH = DownloadPreset::NAME_LENGTH;

    public function __construct(
        private DownloadPresetRepositoryInterface $presets,
        private DeviceOwnershipInterface $devices,
        private TransactionPortInterface $transaction,
    ) {
    }

    /** @return ?list<DownloadPreset> the device's presets, oldest first; null when the device is not the member's */
    public function list(Uuid $member, PublicId $device): ?array
    {
        return $this->devices->ownsDevice($member, $device) ? $this->presets->findOnDevice($member, $device) : null;
    }

    /**
     * @throws NotFoundException        when the device is not the member's
     * @throws DownloadPresetNameTaken  when the device has a preset of the name
     * @throws InvalidArgumentException when the name is blank or too long
     */
    #[AsMessageHandler]
    public function save(SaveDownloadPresetCommand $command): DownloadPreset
    {
        $preset = DownloadPreset::create($command->member, $command->device, $command->name, $command->choices, false);

        return $this->transaction->run(function () use ($command, $preset): DownloadPreset {
            $this->presets->lockDevice($command->member, $command->device);
            if (!$this->devices->ownsDevice($command->member, $command->device)) {
                throw self::deviceNotFound();
            }
            $others = $this->presets->findOnDevice($command->member, $command->device);
            self::assertNameFree($others, $preset);
            $this->presets->add($preset);
            if ($command->isDefault) {
                $this->unmarkDefaults($others);
                $preset->markDefault();
                $this->presets->save($preset);
            }

            return $preset;
        });
    }

    /**
     * @throws NotFoundException        when the device is not the member's or has no such preset
     * @throws DownloadPresetNameTaken  when another preset of the device has the name
     * @throws InvalidArgumentException when the name is blank or too long
     */
    #[AsMessageHandler]
    public function change(ChangeDownloadPresetCommand $command): DownloadPreset
    {
        return $this->transaction->run(function () use ($command): DownloadPreset {
            $this->presets->lockDevice($command->member, $command->device);
            $onDevice = $this->presets->findOnDevice($command->member, $command->device);
            $preset = array_find($onDevice, static fn (DownloadPreset $candidate): bool => $candidate->getPublicId()->equals($command->preset))
                ?? throw self::presetNotFound();
            $others = array_values(array_filter($onDevice, static fn (DownloadPreset $candidate): bool => $candidate !== $preset));
            if ($command->name !== null) {
                $preset->rename($command->name);
                self::assertNameFree($others, $preset);
            }
            if ($command->isDefault === true) {
                $this->unmarkDefaults($others);
                $preset->markDefault();
            } elseif ($command->isDefault === false) {
                $preset->unmarkDefault();
            }
            $this->presets->save($preset);

            return $preset;
        });
    }

    /** @throws NotFoundException when the device is not the member's or has no such preset */
    #[AsMessageHandler]
    public function delete(DeleteDownloadPresetCommand $command): void
    {
        $this->transaction->run(function () use ($command): void {
            $this->presets->lockDevice($command->member, $command->device);
            $preset = $this->presets->findOneOnDevice($command->member, $command->device, $command->preset)
                ?? throw self::presetNotFound();
            $this->presets->remove($preset);
        });
    }

    /** @param list<DownloadPreset> $others */
    private function unmarkDefaults(array $others): void
    {
        foreach ($others as $other) {
            if ($other->isDefault()) {
                $other->unmarkDefault();
                $this->presets->save($other);
            }
        }
    }

    /**
     * @param list<DownloadPreset> $others
     *
     * @throws DownloadPresetNameTaken
     */
    private static function assertNameFree(array $others, DownloadPreset $preset): void
    {
        if (array_any($others, static fn (DownloadPreset $other): bool => $other->getName() === $preset->getName())) {
            throw new DownloadPresetNameTaken();
        }
    }

    private static function deviceNotFound(): NotFoundException
    {
        return new NotFoundException('The device is not one of the member\'s registered devices.');
    }

    private static function presetNotFound(): NotFoundException
    {
        return new NotFoundException('The member has no preset with that ID for the device.');
    }
}
