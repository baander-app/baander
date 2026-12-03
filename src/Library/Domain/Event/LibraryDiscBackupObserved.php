<?php

declare(strict_types=1);

namespace App\Library\Domain\Event;

use App\Shared\Domain\Event\AbstractDomainEvent;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Captured with the scan transaction that reconciled one disc backup observation, so Catalog
 * learns of every committed observation and of none that rolled back.
 *
 * @phpstan-type ObservedTitle array{key: string, number: int, duration: float, chapters: list<array{number: int, start: float, end: float}>, entryPoints?: list<array{search: float, start: float}>|list<array{offset: int, start: float}>, keyframeGap?: float, linear?: bool}
 * @phpstan-type ObservedMetadata array{format: 'dvd'|'bluray', titles: list<ObservedTitle>}
 */
final readonly class LibraryDiscBackupObserved extends AbstractDomainEvent
{
    /** @param ObservedMetadata|null $metadata */
    public function __construct(
        public string $backupId,
        public string $libraryId,
        public string $relativePath,
        public string $kind,
        public bool $present,
        public ?array $metadata,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'library.disc_backup_observed';
    }

    /** @return array{backup_id: string, library_id: string, relative_path: string, kind: string, present: bool, metadata: ObservedMetadata|null, occurred_at: string} */
    public function toPayload(): array
    {
        return [
            'backup_id' => $this->backupId,
            'library_id' => $this->libraryId,
            'relative_path' => $this->relativePath,
            'kind' => $this->kind,
            'present' => $this->present,
            'metadata' => $this->metadata,
            'occurred_at' => $this->occurredAt->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): static
    {
        foreach (['backup_id', 'library_id', 'relative_path', 'kind', 'occurred_at'] as $field) {
            if (!is_string($payload[$field] ?? null)) {
                throw new InvalidArgumentException('Disc backup event field ' . $field . ' must be a string.');
            }
        }
        if (!is_bool($payload['present'] ?? null)) {
            throw new InvalidArgumentException('Disc backup event presence must be a boolean.');
        }
        $occurredAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $payload['occurred_at']);
        if ($occurredAt === false || $occurredAt->format('Y-m-d\TH:i:s.uP') !== $payload['occurred_at']) {
            throw new InvalidArgumentException('Disc backup event occurrence time must be an ISO timestamp with microseconds.');
        }

        return new self(
            $payload['backup_id'],
            $payload['library_id'],
            $payload['relative_path'],
            $payload['kind'],
            $payload['present'],
            self::metadataFromPayload($payload['metadata'] ?? null),
            $occurredAt,
        );
    }

    /**
     * Validates a title table read back from JSON; the transport decoder uses it as well.
     *
     * @return ObservedMetadata|null
     */
    public static function metadataFromPayload(mixed $metadata): ?array
    {
        if ($metadata === null) {
            return null;
        }
        if (!is_array($metadata) || !in_array($metadata['format'] ?? null, ['dvd', 'bluray'], true)
            || !is_array($metadata['titles'] ?? null) || !array_is_list($metadata['titles'])) {
            throw new InvalidArgumentException('Disc backup event metadata must hold a format and a title list.');
        }

        return [
            'format' => $metadata['format'],
            'titles' => array_map(self::title(...), $metadata['titles']),
        ];
    }

    /** @return ObservedTitle */
    private static function title(mixed $title): array
    {
        if (!is_array($title) || !is_string($title['key'] ?? null) || !is_int($title['number'] ?? null)
            || !is_array($title['chapters'] ?? null) || !array_is_list($title['chapters'])) {
            throw new InvalidArgumentException('Disc backup event titles must hold a key, a number and a chapter list.');
        }

        $result = [
            'key' => $title['key'],
            'number' => $title['number'],
            'duration' => self::seconds($title['duration'] ?? null),
            'chapters' => array_map(static function (mixed $chapter): array {
                if (!is_array($chapter) || !is_int($chapter['number'] ?? null)) {
                    throw new InvalidArgumentException('Disc backup event chapters must hold a number.');
                }

                return [
                    'number' => $chapter['number'],
                    'start' => self::seconds($chapter['start'] ?? null),
                    'end' => self::seconds($chapter['end'] ?? null),
                ];
            }, $title['chapters']),
        ];
        // A title table read before the reader listed entry points, keyframe gaps or linearity has none.
        if (array_key_exists('entryPoints', $title)) {
            $result['entryPoints'] = self::entryPoints($title['entryPoints']);
        }
        if (array_key_exists('keyframeGap', $title)) {
            $result['keyframeGap'] = self::seconds($title['keyframeGap']);
        }
        if (array_key_exists('linear', $title)) {
            $result['linear'] = is_bool($title['linear'])
                ? $title['linear']
                : throw new InvalidArgumentException('Disc backup event title linearity must be a boolean.');
        }

        return $result;
    }

    /**
     * A DVD title's entry points hold a time search, a Blu-ray playlist's a byte offset into its stream.
     *
     * @return list<array{search: float, start: float}>|list<array{offset: int, start: float}>
     */
    private static function entryPoints(mixed $entryPoints): array
    {
        if (!is_array($entryPoints) || !array_is_list($entryPoints)) {
            throw new InvalidArgumentException('Disc backup event entry points must be a list.');
        }
        if ($entryPoints !== [] && is_array($entryPoints[0]) && array_key_exists('offset', $entryPoints[0])) {
            return array_map(static function (mixed $entryPoint): array {
                $offset = is_array($entryPoint) ? ($entryPoint['offset'] ?? null) : null;
                if (!is_int($offset) || $offset < 0) {
                    throw new InvalidArgumentException('Disc backup event entry points must hold a byte offset and a start.');
                }

                return ['offset' => $offset, 'start' => self::seconds($entryPoint['start'] ?? null)];
            }, $entryPoints);
        }

        return array_map(static function (mixed $entryPoint): array {
            if (!is_array($entryPoint)) {
                throw new InvalidArgumentException('Disc backup event entry points must hold a search time and a start.');
            }

            return ['search' => self::seconds($entryPoint['search'] ?? null), 'start' => self::seconds($entryPoint['start'] ?? null)];
        }, $entryPoints);
    }

    /** A JSON number without a fraction decodes as an integer. */
    private static function seconds(mixed $value): float
    {
        if (!is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('Disc backup event times must be numbers.');
        }

        return (float) $value;
    }
}
