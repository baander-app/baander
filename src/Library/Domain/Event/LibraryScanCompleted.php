<?php

declare(strict_types=1);

namespace App\Library\Domain\Event;

use App\Shared\Domain\Event\AbstractDomainEvent;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final readonly class LibraryScanCompleted extends AbstractDomainEvent
{
    public function __construct(
        public readonly Uuid $libraryId,
        public readonly int $filesDiscovered,
        public readonly int $filesProcessed,
        ?DateTimeImmutable $occurredAt = null,
        /** How many PDF files lie in a library of books, which takes EPUB files alone. */
        public readonly int $pdfFilesLeftOut = 0,
        /** Whether the server gets the files of the library itself, so that the scan asked for new titles instead of looking for files. */
        public readonly bool $kept = false,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'library.scan_completed';
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new self(
            Uuid::fromString($payload['library_id']),
            (int) $payload['files_discovered'],
            (int) $payload['files_processed'],
            new DateTimeImmutable($payload['occurred_at']),
            (int) ($payload['pdf_files_left_out'] ?? 0),
            ($payload['kept'] ?? false) === true,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'library_id' => $this->libraryId->toString(),
            'files_discovered' => $this->filesDiscovered,
            'files_processed' => $this->filesProcessed,
            'pdf_files_left_out' => $this->pdfFilesLeftOut,
            'kept' => $this->kept,
            'occurred_at' => $this->occurredAt->format(DateTimeImmutable::ATOM),
        ];
    }
}
