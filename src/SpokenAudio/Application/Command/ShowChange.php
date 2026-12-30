<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\SpokenAudio\Application\Exception\InvalidCorrectionException;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Domain\ValueObject\ShowField;

/**
 * New values for some fields of a podcast show. Null empties a field; one left out stays.
 *
 * @phpstan-type Fields array{title?: ?string, author?: ?string, description?: ?string}
 */
final readonly class ShowChange
{
    /** @param Fields $fields */
    public function __construct(private array $fields) {}

    /** @return list<ShowField> */
    public function changedFields(): array
    {
        return array_map(ShowField::from(...), array_keys($this->fields));
    }

    /** @throws InvalidCorrectionException when nothing is changed or a value is not possible */
    public function applyTo(ShowFacts $current): ShowFacts
    {
        if ($this->fields === []) {
            throw InvalidCorrectionException::because('nothing');
        }
        $facts = new ShowFacts(...array_map(CorrectedText::filled(...), $this->fields) + get_object_vars($current));

        return match (true) {
            $facts->title === null => throw InvalidCorrectionException::because('title'),
            $facts->cut() != $facts => throw InvalidCorrectionException::because('length'),
            default => $facts,
        };
    }
}
