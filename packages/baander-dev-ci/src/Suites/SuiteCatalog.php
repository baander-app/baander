<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Configuration\Sources\JsonDocument;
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
    ];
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
        JsonDocument::keys($file->document, ['version', 'requirements', 'suites'], 'test suite catalog');
        $requirements = self::vocabulary($file->document['requirements'] ?? null);
        $defaults = ToolingConfiguration::resolve();
        $known = [
            'images' => array_keys($defaults->images->toArray()),
            'budgets' => array_keys($defaults->budgets->toArray()),
            'requirements' => array_keys($requirements),
            'drivers' => $drivers,
        ];
        $suites = [];
        foreach ($file->entries as $id => $entry) {
            $suites[$id] = self::suite($file->entryPoint($id), $entry, $known);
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
        $id = $entryPoint->id;
        $unknown = array_diff(array_keys($entry), self::ENTRY_KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Test suite ' . $id . ': unknown field ' . implode(', ', $unknown) . '.');
        }
        foreach (['summary', 'driver', 'budget', 'artifacts'] as $required) {
            if (!array_key_exists($required, $entry)) {
                throw new InvalidArgumentException('Test suite ' . $id . ': missing field ' . $required . '.');
            }
        }
        $driver = self::text($entry['driver'], 'Test suite ' . $id . ': driver must name a composed entry.');
        if (!in_array($driver, $known['drivers'], true)) {
            throw new InvalidArgumentException('Test suite ' . $id . ': unknown driver ' . $driver . '.');
        }
        $ci = self::names($id, $entry, 'ci', null, self::NAME);
        if ($ci !== [] && !$entryPoint->kind->runnable()) {
            throw new InvalidArgumentException('Test suite ' . $id . ': a ' . $entryPoint->kind->value . ' is never run by a CI job.');
        }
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
            artifacts: $entry['artifacts'] === null ? null : self::text($entry['artifacts'], 'Test suite ' . $id . ': artifacts must describe a location or be null.'),
            ci: $ci,
        );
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
