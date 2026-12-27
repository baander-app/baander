<?php

declare(strict_types=1);

namespace Baander\Deployment\Turnkey;

use Baander\Configuration\Sources\JsonDocument;
use Baander\Deployment\Presets\Configuration;
use Baander\Deployment\Presets\Generator;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;

/**
 * Generates the private preset configuration for a turnkey installation from its environment,
 * refreshing it on each start; an operator-supplied configuration file is read as written.
 */
final readonly class ConfigurationFile
{
    public const string STATE_DIRECTORY = 'BAANDER_STATE_DIRECTORY';
    public const string STATE_VOLUME = 'BAANDER_STATE_VOLUME';
    public const string CONFIG_FILE = 'BAANDER_CONFIG_FILE';
    public const string PULL_IMAGES = 'BAANDER_PULL_IMAGES';
    public const string NAME = 'BAANDER_NAME';
    public const string SIZE = 'BAANDER_SIZE';
    public const string CAPABILITY = 'BAANDER_CAPABILITY';
    public const string ORIGIN = 'BAANDER_ORIGIN';
    public const string LISTEN_ADDRESS = 'BAANDER_LISTEN_ADDRESS';
    public const string LISTEN_PORT = 'BAANDER_LISTEN_PORT';
    public const string ANNOUNCE_AS = 'BAANDER_ANNOUNCE_AS';
    public const string APPLICATION_IMAGE = 'BAANDER_APPLICATION_IMAGE';
    public const string WORKER_IMAGE = 'BAANDER_WORKER_IMAGE';
    public const string OPERATOR_IMAGE = 'BAANDER_OPERATOR_IMAGE';
    public const string POSTGRES_IMAGE = 'BAANDER_POSTGRES_IMAGE';
    public const string GATEWAY_IMAGE = 'BAANDER_GATEWAY_IMAGE';
    public const string REDIS_IMAGE = 'BAANDER_REDIS_IMAGE';
    public const string HARDWARE_ACCELERATOR = 'BAANDER_HARDWARE_ACCELERATOR';
    public const string HARDWARE_DEVICE = 'BAANDER_HARDWARE_DEVICE';
    public const string HARDWARE_GROUP = 'BAANDER_HARDWARE_GROUP';
    /** Folders of the host as `music=/srv/music:films=/mnt/nas/films`. */
    public const string MEDIA_FOLDERS = 'BAANDER_MEDIA_FOLDERS';
    /** Where the installer keeps the Compose file and `.env`, as the host names it. */
    public const string INSTALL_DIRECTORY = 'BAANDER_INSTALL_DIR';

    public const array REQUIRED_IMAGES = [
        'application' => self::APPLICATION_IMAGE,
        'worker' => self::WORKER_IMAGE,
        'operator' => self::OPERATOR_IMAGE,
        'postgres' => self::POSTGRES_IMAGE,
    ];

    public const array OPTIONAL_IMAGES = [
        'gateway' => self::GATEWAY_IMAGE,
        'redis' => self::REDIS_IMAGE,
    ];

    private bool $managed;

    /** @param array<string,string> $environment */
    public function __construct(public string $path, private array $environment)
    {
        if (!str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('Turnkey preset configuration path must be absolute.');
        }
        $configured = $environment[self::CONFIG_FILE] ?? '';
        $this->managed = $configured === '';
    }

    public function load(): Configuration
    {
        if ($this->managed) {
            $preset = $this->generate();
            $encoded = Generator::encode($preset);
            if ((!file_exists($this->path) && !is_link($this->path)) || @file_get_contents($this->path) !== $encoded) {
                PrivateDirectory::prepare(dirname($this->path));
                AtomicFile::write($this->path, $encoded);
            }

            return Configuration::fromArray($preset);
        }
        if (!file_exists($this->path) && !is_link($this->path)) {
            throw new \InvalidArgumentException('The configured turnkey preset file does not exist: ' . $this->path);
        }

        return Configuration::fromArray(JsonDocument::read($this->path));
    }

    /** @return array<string,mixed> */
    public function generate(): array
    {
        $size = self::value($this->environment, self::SIZE) ?? '16';
        if (preg_match('/^[1-9][0-9]*$/D', $size) !== 1) {
            throw new \InvalidArgumentException(self::SIZE . ' must be a whole number of gigabytes between 1 and 64.');
        }
        $port = self::value($this->environment, self::LISTEN_PORT) ?? '8080';
        if (preg_match('/^[1-9][0-9]{0,4}$/D', $port) !== 1 || (int) $port > 65535) {
            throw new \InvalidArgumentException(self::LISTEN_PORT . ' must be a TCP port between 1 and 65535.');
        }
        $preset = Generator::preset(
            (int) $size,
            self::value($this->environment, self::CAPABILITY) ?? 'transcode',
            self::value($this->environment, self::NAME) ?? 'baander',
            self::value($this->environment, self::ORIGIN) ?? 'http://localhost:' . $port,
            self::value($this->environment, self::LISTEN_ADDRESS) ?? '127.0.0.1',
            (int) $port,
        );
        $announceAs = self::value($this->environment, self::ANNOUNCE_AS);
        if ($announceAs !== null) {
            $preset['listen']['announceAs'] = $announceAs;
        }
        foreach (self::REQUIRED_IMAGES as $role => $variable) {
            $preset['images'][$role] = self::required($this->environment, $variable);
        }
        foreach (self::OPTIONAL_IMAGES as $role => $variable) {
            $reference = self::value($this->environment, $variable);
            if ($reference !== null) {
                $preset['images'][$role] = $reference;
            }
        }
        $accelerator = self::value($this->environment, self::HARDWARE_ACCELERATOR);
        if ($accelerator !== null) {
            $hardware = ['accelerator' => $accelerator];
            $device = self::value($this->environment, self::HARDWARE_DEVICE);
            if ($device !== null) {
                $hardware['device'] = $device;
            }
            $group = self::value($this->environment, self::HARDWARE_GROUP);
            if ($group !== null) {
                if (preg_match('/^[0-9]+$/D', $group) !== 1) {
                    throw new \InvalidArgumentException(self::HARDWARE_GROUP . ' must be a numeric group ID.');
                }
                $hardware['group'] = (int) $group;
            }
            $preset['hardware'] = $hardware;
        } else {
            foreach ([self::HARDWARE_DEVICE, self::HARDWARE_GROUP] as $variable) {
                if (self::value($this->environment, $variable) !== null) {
                    throw new \InvalidArgumentException($variable . ' requires ' . self::HARDWARE_ACCELERATOR . '.');
                }
            }
        }
        $folders = self::mediaFolders(self::value($this->environment, self::MEDIA_FOLDERS) ?? '');
        if ($folders !== []) {
            $preset['mediaFolders'] = $folders;
        }

        // The complete generated document must pass every rule before it is written.
        Configuration::fromArray($preset);

        return $preset;
    }

    /** @return array<array-key,string> */
    private static function mediaFolders(string $entries): array
    {
        $folders = [];
        foreach (preg_split('/:/', $entries, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            [$name, $folder] = array_pad(explode('=', $entry, 2), 2, '');
            if ($name === '' || $folder === '') {
                throw new \InvalidArgumentException(self::MEDIA_FOLDERS . ' must list folders as name=/path with a colon between them, for example music=/srv/music:films=/mnt/films.');
            }
            if (isset($folders[$name])) {
                throw new \InvalidArgumentException(self::MEDIA_FOLDERS . ' has two folders with the name ' . $name . '.');
            }
            $folders[$name] = $folder;
        }

        return $folders;
    }

    /** @param array<string,string> $environment */
    private static function required(array $environment, string $variable): string
    {
        return self::value($environment, $variable)
            ?? throw new \InvalidArgumentException($variable . ' is required for the turnkey deployment.');
    }

    /** @param array<string,string> $environment */
    private static function value(array $environment, string $variable): ?string
    {
        $value = $environment[$variable] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new \InvalidArgumentException($variable . ' must not contain control characters.');
        }

        return $value;
    }
}
