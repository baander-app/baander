<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use InvalidArgumentException;

/** What an estimate measures: a quality-level selection of the source file it was made for, scored with a VMAF model. */
final readonly class EstimateRequest
{
    /** @throws InvalidArgumentException when the selection is not a quality-level conversion or the model is blank */
    public function __construct(
        public SourcePin $source,
        public DownloadSelection $selection,
        public string $model,
    ) {
        if ($selection->rateMode !== RateMode::Quality || trim($model) === '') {
            throw new InvalidArgumentException('An estimate measures a quality-level conversion with a named model.');
        }
    }

    /**
     * @param array<string, mixed> $stored
     *
     * @throws InvalidArgumentException when the stored request breaks an invariant
     */
    public static function fromArray(array $stored): self
    {
        return new self(SourcePin::fromArray($stored['source']), DownloadSelection::fromArray($stored['selection']), (string) $stored['model']);
    }

    /** @return array{source: array{contentHash: string, sizeBytes: int, modifiedAt: int}, selection: array<string, mixed>, model: string} */
    public function toArray(): array
    {
        return ['source' => $this->source->toArray(), 'selection' => $this->selection->toArray(), 'model' => $this->model];
    }
}
