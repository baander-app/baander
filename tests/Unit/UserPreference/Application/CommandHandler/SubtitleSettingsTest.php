<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Application\CommandHandler;

use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Shared\Application\Exception\InvalidSettingValuesException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Application\Service\SettingValueParser;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Command\SetUserSettingCommand;
use App\UserPreference\Application\CommandHandler\SetUserSettingHandler;
use App\UserPreference\Application\Port\UserSettingStoreInterface;
use App\UserPreference\Application\Service\UserSettingsReader;
use App\UserPreference\Application\Settings\VideoSettingDefinitions;
use PHPUnit\Framework\TestCase;

final class SubtitleSettingsTest extends TestCase
{
    public function testSubtitleLanguageNormalizesIndependentlyOfInterfaceLocales(): void
    {
        $member = Uuid::generate();
        $store = $this->createMock(UserSettingStoreInterface::class);
        $store->expects(self::once())->method('save')->with($member, VideoSettingDefinitions::SUBTITLE_LANGUAGE, 'en-gb');
        ($this->handler($store))(new SetUserSettingCommand($member->toString(), VideoSettingDefinitions::SUBTITLE_LANGUAGE, 'eng-GB'));
    }

    public function testMalformedLanguageNeverReachesStorage(): void
    {
        $store = $this->createMock(UserSettingStoreInterface::class);
        $store->expects(self::never())->method('save');
        $this->expectException(InvalidSettingValuesException::class);
        ($this->handler($store))(new SetUserSettingCommand(Uuid::generate()->toString(), VideoSettingDefinitions::SUBTITLE_LANGUAGE, '../../eng'));
    }

    private function handler(UserSettingStoreInterface $store): SetUserSettingHandler
    {
        $reader = new UserSettingsReader(new SettingDefinitionRegistry([new VideoSettingDefinitions()]), $store, $this->createStub(SystemSettingsPortInterface::class));
        return new SetUserSettingHandler($reader, new SettingValueParser(), $store, new PassThroughTransaction(), []);
    }
}
