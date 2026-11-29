<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Interface\Request;

use App\Shared\Interface\Validator\EqSettings;
use App\UserPreference\Interface\Request\SaveAudioPreferencesRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use App\Tests\Fixtures\AudioPreferencePayload;

final class EqSettingsContractTest extends TestCase
{
    public function testSharedSnapshotFixtures(): void
    {
        $fixtures = json_decode(file_get_contents(__DIR__ . '/../../../../Fixtures/Equalizer/snapshots.json'), true, flags: JSON_THROW_ON_ERROR);
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        foreach ($fixtures as $fixture) {
            $violations = $validator->validate(new SaveAudioPreferencesRequest($fixture['value']));
            self::assertSame($fixture['complete'], count($violations) === 0, $fixture['name'] . ': ' . $violations);
        }
    }

    public function testNonFiniteValuesAndUnversionedNewWritesAreRejected(): void
    {
        $validator = Validation::createValidator();
        $payload = AudioPreferencePayload::valid();
        self::assertNotCount(0, $validator->validate($payload, new EqSettings(allowLegacy: false)));
        $payload += ['schemaVersion' => 1, 'eqMode' => 'parametric', 'preampDb' => 0, 'filters' => []];
        self::assertCount(0, $validator->validate($payload, new EqSettings(allowLegacy: false)));
        $payload['preampDb'] = INF;
        self::assertNotCount(0, $validator->validate($payload, new EqSettings()));
    }
}
