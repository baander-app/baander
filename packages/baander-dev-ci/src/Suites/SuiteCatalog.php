<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Configuration\Sources\JsonDocument;
use Baander\Configuration\Suites\EntryKind;
use Baander\Configuration\Suites\EntryPoint;
use Baander\Configuration\Suites\SuiteFile;
use Baander\Configuration\ToolingConfiguration;
use InvalidArgumentException;

/** The typed suite catalog, checked against the tooling defaults and the composed drivers. */
final readonly class SuiteCatalog
{
    private const array ENTRY_KEYS = [
        'id',
        'kind',
        'php',
        'summary',
        'driver',
        'images',
        'budget',
        'budgetOverrides',
        'requirements',
        'browsers',
        'artifacts',
        'ci',
        'base',
        'arguments',
        'defaultArguments',
        'environment',
        'script',
        'switches',
    ];
    /** Fields only a preset names. */
    private const array PRESET_KEYS = ['base', 'arguments', 'defaultArguments', 'environment'];
    /** Fields a hook or child names: package code starts it by id, so only its driver and PHP settings apply. */
    private const array STARTED_KEYS = ['id', 'kind', 'php', 'summary', 'driver'];
    /** Fields a preset takes from its base suite unless it names them itself. */
    private const array INHERITED_KEYS = ['images', 'budget', 'budgetOverrides', 'requirements', 'browsers', 'artifacts'];
    private const array BROWSERS = ['chromium', 'firefox'];
    private const array NOUNS = [
        'images' => 'image role',
        'requirements' => 'host requirement',
        'browsers' => 'browser engine',
        'ci' => 'CI job',
        'budgetOverrides' => 'budget override',
    ];
    private const string NAME = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';
    private const string REQUIREMENT = '/^[a-z][a-z0-9_]*(?:-[a-z0-9_]+)*$/D';
    private const string OVERRIDE = '/^(?:[A-Z][A-Z0-9_]*|--[a-z][a-z0-9-]*)$/D';
    private const string VARIABLE = '/^[A-Z][A-Z0-9_]*$/D';
    /** A bash script below the repository root: no absolute path, no `.` or `..` segment. */
    private const string SCRIPT = '~^[A-Za-z0-9_][A-Za-z0-9_.-]*(?:/[A-Za-z0-9_][A-Za-z0-9_.-]*)*\.sh$~D';

    /**
     * @param array<string,Suite> $suites every entry by id, in catalog order
     * @param array<string,string> $requirements host requirement descriptions by name
     */
    private function __construct(private array $suites, private array $requirements) {}

    /** @param list<string> $drivers the driver keys `scripts/test.php` composes */
    public static function load(array $drivers, ?string $path = null): self
    {
        return self::fromFile(SuiteFile::load($path), $drivers);
    }

    /** @param list<string> $drivers */
    public static function fromFile(SuiteFile $file, array $drivers): self
    {
        JsonDocument::keys($file->document, ['version', 'requirements', 'suites', 'selection'], 'test suite catalog');
        $requirements = self::vocabulary($file->document['requirements'] ?? null);
        $defaults = ToolingConfiguration::resolve();
        $known = [
            'images' => array_keys($defaults->images->toArray()),
            'budgets' => array_keys($defaults->budgets->toArray()),
            'requirements' => array_keys($requirements),
            'drivers' => $drivers,
        ];
        $bases = [];
        foreach ($file->entries as $id => $entry) {
            if ($file->entryPoint($id)->kind !== EntryKind::Preset) {
                $bases[$id] = self::suite($file->entryPoint($id), $entry, $known);
            }
        }
        $suites = [];
        foreach ($file->entries as $id => $entry) {
            $suites[$id] = $bases[$id] ?? self::preset($file->entryPoint($id), $entry, $known, $bases);
        }
        $unused = array_diff($drivers, array_column($suites, 'driver'));
        if ($unused !== []) {
            throw new InvalidArgumentException('Composed drivers without a catalog entry: ' . implode(', ', $unused));
        }
        return new self($suites, $requirements);
    }

    public function find(string $id): ?Suite
    {
        return $this->suites[$id] ?? null;
    }

    /** @return list<Suite> the suites and presets, in catalog order */
    public function listed(): array
    {
        return array_values(array_filter($this->suites, static fn(Suite $suite): bool => $suite->kind->runnable()));
    }

    /** @return array<string,string> host requirement descriptions by name, in catalog order */
    public function requirements(): array
    {
        return $this->requirements;
    }

    /** @return array<string,string> */
    private static function vocabulary(mixed $vocabulary): array
    {
        if (!is_array($vocabulary) || ($vocabulary !== [] && array_is_list($vocabulary))) {
            throw new InvalidArgumentException('The test suite catalog must describe its host requirements.');
        }
        $descriptions = [];
        foreach ($vocabulary as $name => $description) {
            $name = (string) $name;
            if (preg_match(self::REQUIREMENT, $name) !== 1) {
                throw new InvalidArgumentException('Invalid host requirement name: ' . $name);
            }
            $descriptions[$name] = self::text($description, 'Host requirement ' . $name . ' needs a description.');
        }
        return $descriptions;
    }

    /**
     * @param array<mixed> $entry
     * @param array{images:list<string>,budgets:list<string>,requirements:list<string>,drivers:list<string>} $known
     */
    private static function suite(EntryPoint $entryPoint, array $entry, array $known): Suite
    {
        if (!$entryPoint->kind->runnable()) {
            return self::started($entryPoint, $entry, $known['drivers']);
        }
        $id = $entryPoint->id;
        $shell = $entryPoint->kind === EntryKind::Shell;
        self::fields($id, $entry, ['summary', $shell ? 'script' : 'driver', 'budget', 'artifacts']);
        $misplaced = array_intersect(array_keys($entry), self::PRESET_KEYS);
        if ($misplaced !== []) {
            throw new InvalidArgumentException('Test suite ' . $id . ': only a preset names ' . implode(', ', $misplaced) . '.');
        }
        [$driver, $script] = $shell ? [null, self::script($entryPoint, $entry)] : [self::driver($id, $entry, $known['drivers']), null];
        return new Suite(
            id: $id,
            kind: $entryPoint->kind,
            summary: self::text($entry['summary'], 'Test suite ' . $id . ': summary must be a sentence.'),
            driver: $driver,
            images: self::names($id, $entry, 'images', $known['images']),
            budget: self::budget($id, $entry, $known['budgets']),
            ini: $entryPoint->ini,
            requirements: self::names($id, $entry, 'requirements', $known['requirements']),
            browsers: self::names($id, $entry, 'browsers', self::BROWSERS),
            artifacts: self::artifacts($id, $entry['artifacts']),
            ci: self::names($id, $entry, 'ci', null, self::NAME),
            script: $script,
            switches: self::switches($id, $entry['switches'] ?? []),
        );
    }

    /**
     * @param array<mixed> $entry
     * @param list<string> $drivers
     */
    private static function started(EntryPoint $entryPoint, array $entry, array $drivers): Suite
    {
        $id = $entryPoint->id;
        self::fields($id, $entry, ['summary', 'driver']);
        $other = array_diff(array_keys($entry), self::STARTED_KEYS);
        if ($other !== []) {
            throw new InvalidArgumentException(
                'Test suite ' . $id . ': a ' . $entryPoint->kind->value . ' names only its summary, driver and php settings, not ' . implode(', ', $other) . '.',
            );
        }
        return new Suite(
            id: $id,
            kind: $entryPoint->kind,
            summary: self::text($entry['summary'], 'Test suite ' . $id . ': summary must be a sentence.'),
            driver: self::driver($id, $entry, $drivers),
            images: [],
            budget: new Budget(null, null, []),
            ini: $entryPoint->ini,
            requirements: [],
            browsers: [],
            artifacts: null,
            ci: [],
        );
    }

    /**
     * @param array<mixed> $entry
     * @param list<string> $drivers
     */
    private static function driver(string $id, array $entry, array $drivers): string
    {
        if (array_key_exists('script', $entry)) {
            throw new InvalidArgumentException('Test suite ' . $id . ': only a shell drill names a script.');
        }
        $driver = self::text($entry['driver'], 'Test suite ' . $id . ': driver must name a composed entry.');
        if (!in_array($driver, $drivers, true)) {
            throw new InvalidArgumentException('Test suite ' . $id . ': unknown driver ' . $driver . '.');
        }
        return $driver;
    }

    /** @param array<mixed> $entry */
    private static function script(EntryPoint $entryPoint, array $entry): string
    {
        $id = $entryPoint->id;
        if (array_key_exists('driver', $entry)) {
            throw new InvalidArgumentException('Test suite ' . $id . ': a shell drill runs its script and names no driver.');
        }
        if ($entryPoint->ini !== []) {
            throw new InvalidArgumentException('Test suite ' . $id . ': a shell drill takes no PHP settings.');
        }
        if ($entry['budget'] !== null || array_key_exists('budgetOverrides', $entry)) {
            throw new InvalidArgumentException('Test suite ' . $id . ': a shell drill bounds its own steps; its budget must be null.');
        }
        $script = $entry['script'];
        if (!is_string($script) || preg_match(self::SCRIPT, $script) !== 1) {
            throw new InvalidArgumentException('Test suite ' . $id . ': script must name a .sh file below the repository root.');
        }
        return $script;
    }

    /** @return array<string,list<string>> */
    private static function switches(string $id, mixed $switches): array
    {
        if (!is_array($switches) || ($switches !== [] && array_is_list($switches))) {
            throw new InvalidArgumentException('Test suite ' . $id . ': switches must map variable names to their accepted values.');
        }
        $accepted = [];
        foreach ($switches as $name => $values) {
            $name = (string) $name;
            if (preg_match(self::VARIABLE, $name) !== 1 || !is_array($values) || $values === [] || !array_is_list($values)) {
                throw new InvalidArgumentException('Test suite ' . $id . ': switch ' . $name . ' must list its accepted values, the default first.');
            }
            $values = array_map(static fn(mixed $value): string => self::text($value, 'Test suite ' . $id . ': switch ' . $name . ' must list non-empty values.'), $values);
            if (count(array_unique($values)) !== count($values)) {
                throw new InvalidArgumentException('Test suite ' . $id . ': switch ' . $name . ' lists a value twice.');
            }
            $accepted[$name] = $values;
        }
        return $accepted;
    }

    /**
     * @param array<mixed> $entry
     * @param array{images:list<string>,budgets:list<string>,requirements:list<string>,drivers:list<string>} $known
     * @param array<string,Suite> $bases the entries that are not presets
     */
    private static function preset(EntryPoint $entryPoint, array $entry, array $known, array $bases): Suite
    {
        $id = $entryPoint->id;
        self::fields($id, $entry, ['summary', 'base']);
        if (array_key_exists('driver', $entry)) {
            throw new InvalidArgumentException('Test suite ' . $id . ': a preset runs its base suite\'s driver and names none.');
        }
        $taken = array_intersect(array_keys($entry), ['script', 'switches']);
        if ($taken !== []) {
            throw new InvalidArgumentException('Test suite ' . $id . ': a preset takes ' . implode(' and ', $taken) . ' from its base.');
        }
        $name = self::text($entry['base'], 'Test suite ' . $id . ': base must name a suite.');
        $base = $bases[$name] ?? null;
        if ($base?->kind !== EntryKind::Suite && $base?->kind !== EntryKind::Shell) {
            throw new InvalidArgumentException('Test suite ' . $id . ': base ' . $name . ' is not a suite or shell drill in the catalog.');
        }
        $unbounded = array_intersect(array_keys($entry), ['php', 'budget', 'budgetOverrides']);
        if ($base->kind === EntryKind::Shell && $unbounded !== []) {
            throw new InvalidArgumentException('Test suite ' . $id . ': a preset of a shell drill names no ' . implode(', ', $unbounded) . '.');
        }
        if (array_key_exists('budgetOverrides', $entry) && !array_key_exists('budget', $entry)) {
            throw new InvalidArgumentException('Test suite ' . $id . ': budgetOverrides needs the budget it overrides.');
        }
        $own = array_intersect_key($entry, array_flip(self::INHERITED_KEYS));
        return new Suite(
            id: $id,
            kind: EntryKind::Preset,
            summary: self::text($entry['summary'], 'Test suite ' . $id . ': summary must be a sentence.'),
            driver: $base->driver,
            images: array_key_exists('images', $own) ? self::names($id, $own, 'images', $known['images']) : $base->images,
            budget: array_key_exists('budget', $own) ? self::budget($id, $own, $known['budgets']) : $base->budget,
            ini: [...$base->ini, ...$entryPoint->ini],
            requirements: array_key_exists('requirements', $own) ? self::names($id, $own, 'requirements', $known['requirements']) : $base->requirements,
            browsers: array_key_exists('browsers', $own) ? self::names($id, $own, 'browsers', self::BROWSERS) : $base->browsers,
            artifacts: array_key_exists('artifacts', $own) ? self::artifacts($id, $own['artifacts']) : $base->artifacts,
            ci: self::names($id, $entry, 'ci', null, self::NAME),
            base: $base->id,
            arguments: self::arguments($id, $entry, 'arguments'),
            defaultArguments: self::arguments($id, $entry, 'defaultArguments'),
            environment: self::switched($id, self::environment($id, $entry['environment'] ?? []), $base->switches),
            script: $base->script,
            switches: $base->switches,
        );
    }

    /**
     * Refuses a preset value its base's switch does not accept.
     *
     * @param array<string,string> $environment
     * @param array<string,list<string>> $switches
     * @return array<string,string>
     */
    private static function switched(string $id, array $environment, array $switches): array
    {
        foreach (array_intersect_key($environment, $switches) as $name => $value) {
            if (!in_array($value, $switches[$name], true)) {
                throw new InvalidArgumentException('Test suite ' . $id . ': ' . $name . ' accepts ' . implode(', ', $switches[$name]) . ', not ' . $value . '.');
            }
        }
        return $environment;
    }

    /**
     * @param array<mixed> $entry
     * @param list<string> $required
     */
    private static function fields(string $id, array $entry, array $required): void
    {
        $unknown = array_diff(array_keys($entry), self::ENTRY_KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Test suite ' . $id . ': unknown field ' . implode(', ', $unknown) . '.');
        }
        foreach ($required as $field) {
            if (!array_key_exists($field, $entry)) {
                throw new InvalidArgumentException('Test suite ' . $id . ': missing field ' . $field . '.');
            }
        }
    }

    private static function artifacts(string $id, mixed $value): ?string
    {
        return $value === null ? null : self::text($value, 'Test suite ' . $id . ': artifacts must describe a location or be null.');
    }

    /**
     * @param array<mixed> $entry
     * @return list<string>
     */
    private static function arguments(string $id, array $entry, string $field): array
    {
        $values = $entry[$field] ?? [];
        if (!is_array($values) || !array_is_list($values)) {
            throw new InvalidArgumentException('Test suite ' . $id . ': ' . $field . ' must be a list.');
        }
        return array_map(static fn(mixed $value): string => self::text($value, 'Test suite ' . $id . ': ' . $field . ' must hold non-empty strings.'), $values);
    }

    /** @return array<string,string> */
    private static function environment(string $id, mixed $variables): array
    {
        if (!is_array($variables) || ($variables !== [] && array_is_list($variables))) {
            throw new InvalidArgumentException('Test suite ' . $id . ': environment must map variable names to values.');
        }
        $environment = [];
        foreach ($variables as $name => $value) {
            $name = (string) $name;
            if (preg_match(self::VARIABLE, $name) !== 1 || !is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException('Test suite ' . $id . ': invalid environment variable ' . $name . '.');
            }
            $environment[$name] = $value;
        }
        return $environment;
    }

    /**
     * @param array<mixed> $entry
     * @param list<string> $budgets
     */
    private static function budget(string $id, array $entry, array $budgets): Budget
    {
        $value = $entry['budget'];
        $overrides = self::names($id, $entry, 'budgetOverrides', null, self::OVERRIDE);
        if (is_string($value) && !in_array($value, $budgets, true)) {
            throw new InvalidArgumentException('Test suite ' . $id . ': unknown budget ' . $value . '.');
        }
        if (!is_string($value) && !(is_int($value) && $value > 0) && $value !== null) {
            throw new InvalidArgumentException('Test suite ' . $id . ': budget must name a tooling budget, give positive seconds, or be null.');
        }
        if ($overrides !== [] && !is_string($value)) {
            throw new InvalidArgumentException('Test suite ' . $id . ': only a named budget has overrides.');
        }
        return is_string($value) ? new Budget($value, null, $overrides) : new Budget(null, $value, []);
    }

    /**
     * @param array<mixed> $entry
     * @param list<string>|null $allowed
     * @return list<string>
     */
    private static function names(string $id, array $entry, string $field, ?array $allowed, string $pattern = '/./'): array
    {
        $values = $entry[$field] ?? [];
        if (!is_array($values) || !array_is_list($values)) {
            throw new InvalidArgumentException('Test suite ' . $id . ': ' . $field . ' must be a list.');
        }
        $names = [];
        foreach ($values as $value) {
            if (!is_string($value) || preg_match($pattern, $value) !== 1 || ($allowed !== null && !in_array($value, $allowed, true))) {
                $name = is_string($value) ? $value : get_debug_type($value);
                throw new InvalidArgumentException('Test suite ' . $id . ': unknown ' . self::NOUNS[$field] . ' ' . $name . '.');
            }
            if (in_array($value, $names, true)) {
                throw new InvalidArgumentException('Test suite ' . $id . ': ' . $field . ' names ' . $value . ' twice.');
            }
            $names[] = $value;
        }
        return $names;
    }

    private static function text(mixed $value, string $message): string
    {
        if (!is_string($value) || trim($value) === '' || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new InvalidArgumentException($message);
        }
        return $value;
    }
}
