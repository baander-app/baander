<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Interface\Request;

use App\Shared\Infrastructure\OpenApi\NativeOpenApiExporter;
use App\UserPreference\Interface\Controller\AudioPreferencesController;
use App\UserPreference\Interface\Controller\EqDeviceProfileController;
use JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use App\Tests\Fixtures\AudioPreferencePayload;

final class EqSettingsOpenApiContractTest extends TestCase
{
    public function testExportedInputSchemasAcceptOnlyTheirSupportedCompleteSnapshots(): void
    {
        $schemas = $this->schemas();
        $create = $schemas->CreateEqDeviceProfileRequest->properties->payload;
        $audio = $schemas->SaveAudioPreferencesRequest->properties->payload;
        foreach (['schemaVersion', 'eqMode', 'preampDb', 'filters'] as $field) {
            self::assertObjectNotHasProperty($field, $audio->oneOf[0]->properties);
            self::assertNotContains($field, $audio->oneOf[0]->required);
        }
        $fixtures = json_decode(file_get_contents(__DIR__ . '/../../../../Fixtures/Equalizer/snapshots.json'), flags: JSON_THROW_ON_ERROR);
        foreach ($fixtures as $fixture) {
            $versioned = $fixture->complete && isset($fixture->value->schemaVersion);
            self::assertSame($versioned, $this->accepts($create, $fixture->value), 'Profile create: ' . $fixture->name);
            self::assertSame($fixture->complete, $this->accepts($audio, $fixture->value), 'Audio preferences: ' . $fixture->name);
        }
    }

    public function testVersionFieldsAreRequiredOnTheSnapshotAndNotItsGraphicBands(): void
    {
        $schemas = $this->schemas();
        $create = $schemas->CreateEqDeviceProfileRequest->properties->payload;
        $payload = (object) (AudioPreferencePayload::valid() + [
            'schemaVersion' => 1,
            'eqMode' => 'graphic',
            'preampDb' => 0,
            'filters' => [],
        ]);
        $payload = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        self::assertTrue($this->accepts($create, $payload));
        foreach (['schemaVersion', 'eqMode', 'preampDb', 'filters'] as $field) {
            $incomplete = clone $payload;
            unset($incomplete->{$field});
            self::assertFalse($this->accepts($create, $incomplete), 'Missing snapshot field: ' . $field);
        }
        $payload->bands[0]->schemaVersion = 1;
        self::assertFalse($this->accepts($create, $payload), 'Snapshot fields must not leak into a graphic band.');
    }

    public function testResourcePreservesHistoricalEmptyArraysAndOpaqueObjects(): void
    {
        $payload = $this->schemas()->EqDeviceProfileResource->properties->payload;
        self::assertTrue($this->accepts($payload, []));
        self::assertTrue($this->accepts($payload, (object) ['legacy' => (object) ['gain' => 4]]));
        self::assertFalse($this->accepts($payload, 'not-settings'));
    }

    private function accepts(object $schema, mixed $value): bool
    {
        $validator = new Validator();
        $validator->validate($value, $schema);

        return $validator->isValid();
    }

    private function schemas(): object
    {
        $routes = new RouteCollection();
        $routes->add('profile_create', new Route(
            '/api/user/eq-profiles/',
            ['_controller' => EqDeviceProfileController::class . '::create'],
            methods: ['POST'],
        ));
        $routes->add('audio_update', new Route(
            '/api/user/audio-preferences/',
            ['_controller' => AudioPreferencesController::class . '::update'],
            methods: ['PUT'],
        ));
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);

        return json_decode(new NativeOpenApiExporter($router)->render(), flags: JSON_THROW_ON_ERROR)->components->schemas;
    }
}
