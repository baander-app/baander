<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use App\Shared\Application\DTO\DeploymentProfile;
use Baander\Configuration\Sources\JsonDocument;
use Baander\Deployment\Preset;
use Baander\Deployment\Presets\Configuration;
use Baander\Deployment\Presets\Generator;
use PHPUnit\Framework\TestCase;

final class PresetGeneratorTest extends TestCase
{
    /** @return array{0:int,1:string} the size and capability a shipped example file's name carries */
    private static function exampleIdentity(string $file): array
    {
        self::assertSame(1, preg_match('/^example-(\d+)gb-(remux|transcode)\.json$/D', $file, $match), $file);

        return [(int) $match[1], $match[2]];
    }

    public function testEveryShippedExampleIsTheGeneratorOutputAtItsStep(): void
    {
        $examples = glob(dirname(__DIR__, 3) . '/deploy/preset/example-*.json') ?: [];
        self::assertCount(14, $examples);
        foreach ($examples as $path) {
            [$gigabytes, $capability] = self::exampleIdentity(basename($path));
            $preset = Generator::preset($gigabytes, $capability);
            self::assertSame((string) file_get_contents($path), Generator::encode($preset), $path);
        }
    }

    /**
     * The preset roles have no environment override, unlike nginx and developmentRedis, so a
     * generated preset does not depend on the shell it runs in; the pairs still name one image.
     */
    public function testThePresetImagesAreTheRepositoryGatewayAndRedisImages(): void
    {
        $images = (string) file_get_contents(dirname(__DIR__, 2) . '/baander-configuration/resources/tooling-defaults.json')
            |> (static fn(string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR)['images']);
        self::assertSame($images['nginx']['reference'], $images['presetGateway']['reference']);
        self::assertSame($images['developmentRedis']['reference'], $images['presetRedis']['reference']);
    }

    public function testABetweenStepsSizeInterpolatesEverySettingBetweenItsBracketingSteps(): void
    {
        $twelve = Generator::preset(12, 'remux');
        self::assertSame('baander-12gb-remux', $twelve['name']);
        self::assertSame(['webWorkers' => 3, 'databaseSlots' => 8, 'ordinaryConsumers' => 3, 'sharedBuffersMiB' => 224, 'workMemMiB' => 12, 'copySlots' => 6], $twelve['size']);
        self::assertSame(['redisMaxmemoryMiB' => 192], $twelve['resources']);

        $three = Generator::preset(3, 'transcode');
        self::assertSame(['webWorkers' => 2, 'databaseSlots' => 4, 'ordinaryConsumers' => 1, 'sharedBuffersMiB' => 96, 'workMemMiB' => 3, 'videoSlots' => 1, 'audioSlots' => 2], $three['size']);
        self::assertSame(['redisMaxmemoryMiB' => 112], $three['resources']);
    }

    public function testABetweenStepsPresetValidatesAndItsSlotsFitThePoolerBounds(): void
    {
        $preset = Generator::preset(12, 'transcode', origin: 'https://baander.example', address: '192.0.2.10', port: 8443);
        $configuration = Configuration::fromArray($preset);
        self::assertSame('https://baander.example', $configuration->origin);

        $settings = $configuration->profileSettings();
        $profile = new DeploymentProfile(
            $settings['capability'],
            $settings['webWorkers'],
            $settings['doctrinePoolSlots'],
            $settings['ordinaryConsumerLimit'],
            $settings['sharedCopySlots'],
            $settings['videoEncoderSlots'],
            $settings['audioEncoderSlots'],
        );
        $profile->mediaSlotBounds()?->assertAccepts($profile->videoEncoderSlots, $profile->audioEncoderSlots);
    }

    public function testSizesOutsideTheLadderAreRefused(): void
    {
        foreach ([0, 65] as $gigabytes) {
            try {
                Generator::preset($gigabytes, 'remux');
                self::fail('A size outside the ladder generated a preset.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Generate requires a whole number of gigabytes between 1 and 64; the ladder ends at its largest step.', $error->getMessage());
            }
        }
    }

    public function testTheGenerateCommandWritesAStepPresetIdenticalToItsShippedExample(): void
    {
        $directory = sys_get_temp_dir() . '/baander-generator-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $output = $directory . '/preset.json';
        try {
            self::assertSame(0, Preset::main(['generate', '--size', '8', '--capability', 'remux', '--output', $output], dirname(__DIR__, 3), getenv()));
            self::assertSame(
                (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/preset/example-8gb-remux.json'),
                (string) file_get_contents($output),
            );
        } finally {
            @unlink($output);
            @rmdir($directory);
        }
    }

    public function testTheGenerateCommandRefusesASizeOutsideTheLadder(): void
    {
        try {
            Preset::main(['generate', '--size', '0', '--capability', 'remux'], dirname(__DIR__, 3), getenv());
            self::fail('The generate command accepted a size outside the ladder.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('Generate requires --size as whole gigabytes and --capability as remux or transcode.', $error->getMessage());
        }
    }

    public function testTheGenerateCommandRefusesARelativeOutputPath(): void
    {
        try {
            Preset::main(['generate', '--size', '8', '--capability', 'remux', '--output', 'preset.json'], dirname(__DIR__, 3), getenv());
            self::fail('The generate command accepted a relative output path.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('Generate requires an absolute --output path.', $error->getMessage());
        }
    }
}
