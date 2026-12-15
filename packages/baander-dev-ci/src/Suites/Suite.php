<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Configuration\Suites\EntryKind;

/** One entry of the suite catalog. */
final readonly class Suite
{
    /**
     * @param string $driver key of the composed entry in `scripts/test.php`
     * @param list<string> $images ImageCatalog roles the suite starts
     * @param array<string,string> $ini PHP ini settings, by directive
     * @param list<string> $requirements host requirement names from the catalog's vocabulary
     * @param list<string> $browsers browser engines the suite drives
     * @param list<string> $ci CI jobs that run the suite
     */
    public function __construct(
        public string $id,
        public EntryKind $kind,
        public string $summary,
        public string $driver,
        public array $images,
        public Budget $budget,
        public array $ini,
        public array $requirements,
        public array $browsers,
        public ?string $artifacts,
        public array $ci,
    ) {}
}
