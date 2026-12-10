<?php

declare(strict_types=1);

namespace Baander\Deployment\Presets;

use Baander\Configuration\ToolingConfiguration;

/**
 * A deployment preset generated from the host's memory size.
 *
 * The seven ladder steps are this class's one source of truth: the shipped example files are its
 * output at their sizes, a test pins them byte for byte, and any whole-gigabyte size between two
 * steps takes each setting's linear interpolation between them, rounded half away from zero. A
 * generated preset carries the example defaults for everything the size does not decide — the
 * dual-stack edge network, the repository's image references, no secrets — so an operator
 * generates, sets the images and origin, and renders.
 */
final class Generator
{
    /** The ladder steps in gigabytes, each with its full setting row: shared process and PostgreSQL values, remux copy slots, transcode video and audio slots, and the Redis dataset bound. */
    private const array STEPS = [
        1 => ['webWorkers' => 1, 'databaseSlots' => 2, 'ordinaryConsumers' => 1, 'sharedBuffersMiB' => 32, 'workMemMiB' => 2, 'copySlots' => 1, 'videoSlots' => 0, 'audioSlots' => 2, 'redisMaxmemoryMiB' => 32],
        2 => ['webWorkers' => 1, 'databaseSlots' => 3, 'ordinaryConsumers' => 1, 'sharedBuffersMiB' => 64, 'workMemMiB' => 2, 'copySlots' => 1, 'videoSlots' => 0, 'audioSlots' => 2, 'redisMaxmemoryMiB' => 32],
        4 => ['webWorkers' => 2, 'databaseSlots' => 4, 'ordinaryConsumers' => 1, 'sharedBuffersMiB' => 128, 'workMemMiB' => 4, 'copySlots' => 2, 'videoSlots' => 1, 'audioSlots' => 2, 'redisMaxmemoryMiB' => 192],
        8 => ['webWorkers' => 2, 'databaseSlots' => 6, 'ordinaryConsumers' => 2, 'sharedBuffersMiB' => 192, 'workMemMiB' => 8, 'copySlots' => 4, 'videoSlots' => 3, 'audioSlots' => 6, 'redisMaxmemoryMiB' => 192],
        16 => ['webWorkers' => 4, 'databaseSlots' => 10, 'ordinaryConsumers' => 4, 'sharedBuffersMiB' => 256, 'workMemMiB' => 16, 'copySlots' => 8, 'videoSlots' => 8, 'audioSlots' => 12, 'redisMaxmemoryMiB' => 192],
        32 => ['webWorkers' => 8, 'databaseSlots' => 12, 'ordinaryConsumers' => 4, 'sharedBuffersMiB' => 512, 'workMemMiB' => 32, 'copySlots' => 8, 'videoSlots' => 12, 'audioSlots' => 16, 'redisMaxmemoryMiB' => 256],
        64 => ['webWorkers' => 12, 'databaseSlots' => 16, 'ordinaryConsumers' => 4, 'sharedBuffersMiB' => 1024, 'workMemMiB' => 64, 'copySlots' => 8, 'videoSlots' => 16, 'audioSlots' => 24, 'redisMaxmemoryMiB' => 384],
    ];

    public const string DEFAULT_ORIGIN = 'http://baander.app:8080';
    public const string DEFAULT_ADDRESS = '127.0.0.1';
    public const int DEFAULT_PORT = 8080;

    /**
     * @return array<string,mixed> a complete preset configuration for the size and capability
     * @throws \InvalidArgumentException when the size falls outside the ladder or a value breaks a bound
     */
    public static function preset(int $gigabytes, string $capability, ?string $name = null, string $origin = self::DEFAULT_ORIGIN, string $address = self::DEFAULT_ADDRESS, int $port = self::DEFAULT_PORT): array
    {
        $row = self::row($gigabytes);
        $size = [
            'webWorkers' => $row['webWorkers'],
            'databaseSlots' => $row['databaseSlots'],
            'ordinaryConsumers' => $row['ordinaryConsumers'],
            'sharedBuffersMiB' => $row['sharedBuffersMiB'],
            'workMemMiB' => $row['workMemMiB'],
            ...($capability === 'remux' ? ['copySlots' => $row['copySlots']] : ['videoSlots' => $row['videoSlots'], 'audioSlots' => $row['audioSlots']]),
        ];
        $preset = [
            'version' => 2,
            'name' => $name ?? 'baander-' . $gigabytes . 'gb-' . $capability,
            'capability' => $capability,
            'size' => $size,
            'origin' => $origin,
            'listen' => ['address' => $address, 'port' => $port, 'frontProxies' => []],
            'network' => ['subnet' => '10.231.0.0/28', 'ipv6' => true, 'subnet6' => 'fd00:baa:231::/64'],
            'images' => self::images(),
            'environment' => ['DB_USERNAME' => 'baander', 'DB_DATABASE' => 'baander', 'MAILER_DSN' => 'null://null'],
            'resources' => ['redisMaxmemoryMiB' => $row['redisMaxmemoryMiB']],
        ];
        // The full preset must satisfy every rule a hand-written one does before it leaves the generator.
        Configuration::fromArray($preset);

        return $preset;
    }

    /** @return array<string,string> */
    private static function images(): array
    {
        $catalog = ToolingConfiguration::resolve()->images;
        return [
            'application' => $catalog->role('application')->reference,
            'worker' => 'baander-worker:local',
            'operator' => 'baander-operator:local',
            'postgres' => $catalog->role('postgres')->reference,
            'gateway' => $catalog->role('presetGateway')->reference,
            'redis' => $catalog->role('presetRedis')->reference,
        ];
    }

    /** @return string the preset as the repository's example files are serialized */
    /** @param array<string,mixed> $preset */
    public static function encode(array $preset): string
    {
        return json_encode($preset, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * The ladder row for a whole-gigabyte size: the step itself, or each setting's linear
     * interpolation between the bracketing steps, rounded half away from zero.
     *
     * @return array<string,int>
     */
    private static function row(int $gigabytes): array
    {
        if (isset(self::STEPS[$gigabytes])) {
            return self::STEPS[$gigabytes];
        }
        $sizes = array_keys(self::STEPS);
        if ($gigabytes < $sizes[0] || $gigabytes > $sizes[count($sizes) - 1]) {
            throw new \InvalidArgumentException('Generate requires a whole number of gigabytes between 1 and 64; the ladder ends at its largest step.');
        }
        [$lower, $upper] = [$sizes[0], $sizes[count($sizes) - 1]];
        foreach ($sizes as $size) {
            if ($size < $gigabytes) {
                $lower = $size;
            }
            if ($size > $gigabytes) {
                $upper = $size;
                break;
            }
        }
        $span = $upper - $lower;
        if ($span < 1) {
            throw new \LogicException('Ladder steps must bracket a between-steps size.');
        }
        $share = ($gigabytes - $lower) / $span;
        $row = [];
        foreach (self::STEPS[$lower] as $setting => $value) {
            $row[$setting] = (int) round($value + (self::STEPS[$upper][$setting] - $value) * $share);
        }

        return $row;
    }
}
