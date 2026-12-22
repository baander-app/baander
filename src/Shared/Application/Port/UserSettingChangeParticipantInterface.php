<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A context whose member-facing work depends on a user setting, such as the download permission,
 * and revisits that work when the setting changes. UserPreference calls every implementation,
 * found by this interface's tag, so UserPreference never names the context.
 *
 * UserPreference calls each one inside the transaction that stores or removes the setting choice,
 * after the write and before the commit, so a participant that fails rolls the change back. A
 * participant locks its own rows and only writes its own rows: it pushes nothing to live
 * connections and dispatches no event whose listeners do.
 */
#[AutoconfigureTag]
interface UserSettingChangeParticipantInterface
{
    /**
     * Requires the open transaction that wrote the setting choice.
     *
     * @param bool|int|string|null $value the stored value, or null when the explicit choice was removed
     */
    public function userSettingChanged(Uuid $userId, string $key, bool|int|string|null $value): void;
}
