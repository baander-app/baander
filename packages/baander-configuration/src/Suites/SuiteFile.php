<?php

declare(strict_types=1);

namespace Baander\Configuration\Suites;

use Baander\Configuration\Sources\JsonDocument;

/**
 * Reads the test suite catalog and resolves its entry points. This layer owns each entry's id,
 * kind and PHP ini settings; `Baander\DevCi\Suites\SuiteCatalog` validates the other fields.
 */
final readonly class SuiteFile
{
    private const string ID = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';
    private const string DIRECTIVE = '/^[a-z_][a-z0-9_]*(?:\.[a-z0-9_]+)*$/D';

    /**
     * @param array<mixed> $document the whole catalog, objects as arrays
     * @param array<string,array<mixed>> $entries every entry by id, in catalog order
     * @param array<string,EntryPoint> $entryPoints
     */
    private function __construct(public array $document, public array $entries, private array $entryPoints) {}

    public static function path(): string
    {
        return dirname(__DIR__, 2) . '/resources/test-suites.json';
    }

    public static function load(?string $path = null): self
    {
        return JsonDocument::object($path ?? self::path()) |> self::plain(...) |> self::fromArray(...);
    }

    public static function fromArray(mixed $document): self
    {
        if (!is_array($document) || ($document['version'] ?? null) !== 1) {
            throw new \InvalidArgumentException('Unsupported test suite catalog version.');
        }
        $suites = $document['suites'] ?? null;
        if (!is_array($suites) || !array_is_list($suites)) {
            throw new \InvalidArgumentException('The test suite catalog must list its suites.');
        }
        $entries = [];
        $entryPoints = [];
        foreach ($suites as $position => $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;
            if (!is_array($entry) || !is_string($id) || preg_match(self::ID, $id) !== 1) {
                throw new \InvalidArgumentException('Test suite entry ' . ($position + 1) . ' needs a lowercase, hyphenated id.');
            }
            if (isset($entries[$id])) {
                throw new \InvalidArgumentException('Duplicate test suite id: ' . $id);
            }
            $kind = $entry['kind'] ?? null;
            $kind = (is_string($kind) ? EntryKind::tryFrom($kind) : null)
                ?? throw new \InvalidArgumentException('Test suite ' . $id . ': kind must be suite, preset, shell, hook or child.');
            $entries[$id] = $entry;
            $entryPoints[$id] = new EntryPoint($id, $kind, self::ini($id, $entry['php'] ?? []));
        }
        return new self($document, $entries, $entryPoints);
    }

    public function entryPoint(string $id): EntryPoint
    {
        return $this->entryPoints[$id] ?? throw new \InvalidArgumentException('Unknown test suite entry: ' . $id);
    }

    /** The seconds an entry fixes as its own budget; a named budget, none or a non-positive value is refused. */
    public function seconds(string $id): int
    {
        $this->entryPoint($id);
        $budget = $this->entries[$id]['budget'] ?? null;
        if (!is_int($budget) || $budget < 1) {
            throw new \InvalidArgumentException('Test suite ' . $id . ' fixes no budget in seconds.');
        }
        return $budget;
    }

    /** The hook package code starts by this id; any other entry kind is refused. */
    public function hook(string $id): EntryPoint
    {
        return $this->ofKind($id, EntryKind::Hook);
    }

    /** The child process package code starts by this id; any other entry kind is refused. */
    public function child(string $id): EntryPoint
    {
        return $this->ofKind($id, EntryKind::Child);
    }

    private function ofKind(string $id, EntryKind $kind): EntryPoint
    {
        $entryPoint = $this->entryPoint($id);
        if ($entryPoint->kind !== $kind) {
            throw new \InvalidArgumentException('Test suite entry ' . $id . ' is a ' . $entryPoint->kind->value . ', not a ' . $kind->value . '.');
        }
        return $entryPoint;
    }

    /** @return array<string,string> */
    private static function ini(string $id, mixed $settings): array
    {
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw new \InvalidArgumentException('Test suite ' . $id . ': php must map ini directives to values.');
        }
        $ini = [];
        foreach ($settings as $directive => $value) {
            $directive = (string) $directive;
            if (
                preg_match(self::DIRECTIVE, $directive) !== 1
                || !is_string($value)
                || $value === ''
                || preg_match('/[\x00-\x20\x7f]/', $value) === 1
            ) {
                throw new \InvalidArgumentException('Test suite ' . $id . ': invalid PHP ini setting ' . $directive . '.');
            }
            $ini[$directive] = $value;
        }
        return $ini;
    }

    private static function plain(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        return is_array($value) ? array_map(self::plain(...), $value) : $value;
    }
}
