<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Shared\Application\Port\SystemSettingStoreInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use LogicException;

/** The settings of a server whose administrator has turned audio conversion on and changed nothing else. */
final class ConversionsTurnedOn implements SystemSettingStoreInterface
{
    public function all(): array
    {
        return [TranscodeSettingDefinitions::ENABLED => true];
    }

    public function find(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    public function save(array $values): void
    {
        throw new LogicException('No test changes these settings.');
    }

    public function delete(string $key): void
    {
        throw new LogicException('No test changes these settings.');
    }
}
