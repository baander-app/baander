<?php

declare(strict_types=1);

namespace App\Reading\Application\Settings;

use App\Shared\Application\Port\SettingDefinitionProviderInterface;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;

final class ReadingSettingDefinitions implements SettingDefinitionProviderInterface
{
    public const string RECOGNIZE_TEXT = 'reading.recognize_text';

    public function definitions(): iterable
    {
        yield new SettingDefinition(
            key: self::RECOGNIZE_TEXT,
            type: SettingValueType::Boolean,
            scope: SettingScope::System,
            label: 'Recognize text on scanned pages',
            description: 'Read the words of magazine pages that are only pictures, one page at a time in the background, so that they can be searched and highlighted',
            group: 'Content',
            default: true,
            enforced: true,
        );
    }
}
