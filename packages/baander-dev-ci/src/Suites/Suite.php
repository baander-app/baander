<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Configuration\Suites\EntryKind;

/**
 * One entry of the suite catalog. A preset carries its base suite's driver or script;
 * `scripts/test.php` calls that driver, or runs that script with bash, with the preset's
 * arguments in front of the caller's and the preset's environment in effect.
 */
final readonly class Suite
{
    /**
     * @param string|null $driver key of the composed entry in `scripts/test.php`; null for a shell drill
     * @param list<string> $images ImageCatalog roles the suite starts
     * @param array<string,string> $ini PHP ini settings, by directive
     * @param list<string> $requirements host requirement names from the catalog's vocabulary
     * @param list<string> $browsers browser engines the suite drives
     * @param list<string> $ci CI jobs that run the suite
     * @param string|null $base the suite a preset runs
     * @param list<string> $arguments arguments a preset puts before the caller's
     * @param list<string> $defaultArguments arguments a preset passes when the caller passes none
     * @param array<string,string> $environment variables a preset sets while its base suite runs
     * @param string|null $script a shell drill's bash script, relative to the repository root
     * @param array<string,list<string>> $switches variables the entry reads, each with its accepted
     *        values, the default first
     */
    public function __construct(
        public string $id,
        public EntryKind $kind,
        public string $summary,
        public ?string $driver,
        public array $images,
        public Budget $budget,
        public array $ini,
        public array $requirements,
        public array $browsers,
        public ?string $artifacts,
        public array $ci,
        public ?string $base = null,
        public array $arguments = [],
        public array $defaultArguments = [],
        public array $environment = [],
        public ?string $script = null,
        public array $switches = [],
    ) {}

    /**
     * @param list<string> $arguments the caller's arguments
     * @return list<string> what the driver receives
     */
    public function arguments(array $arguments): array
    {
        return [...$this->arguments, ...($arguments === [] ? $this->defaultArguments : $arguments)];
    }
}
