<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\SpokenAudio\Application\Exception\InvalidCorrectionException;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\EpisodeField;

/**
 * New values for some fields of a podcast episode. Null empties a field; one left out stays.
 *
 * @phpstan-type Fields array{title?: ?string, date?: ?string, season?: ?int, number?: ?int, description?: ?string}
 */
final readonly class EpisodeChange
{
    /** @param Fields $fields */
    public function __construct(private array $fields) {}

    /** @return list<EpisodeField> */
    public function changedFields(): array
    {
        return array_map(EpisodeField::from(...), array_keys($this->fields));
    }

    /** @throws InvalidCorrectionException when nothing is changed or a value is not possible */
    public function applyTo(EpisodeFacts $current): EpisodeFacts
    {
        if ($this->fields === []) {
            throw InvalidCorrectionException::because('nothing');
        }
        $values = array_intersect_key($this->fields, ['season' => true, 'number' => true])
            + array_map(CorrectedText::filled(...), array_intersect_key($this->fields, ['title' => true, 'description' => true]));
        if (array_key_exists('date', $this->fields)) {
            $isDay = preg_match('/^\d{4}-\d\d-\d\d$/D', $this->fields['date'] ?? '') === 1;
            $values['date'] = ($isDay ? EpisodeDate::fromText($this->fields['date'], DateSource::Corrected) : null) ?? throw InvalidCorrectionException::because('date');
        }
        $facts = new EpisodeFacts(...$values + get_object_vars($current));
        $cut = $facts->cut();

        return match (true) {
            $facts->title === null => throw InvalidCorrectionException::because('title'),
            [$cut->season, $cut->number] !== [$facts->season, $facts->number] => throw InvalidCorrectionException::because('number'),
            $cut != $facts => throw InvalidCorrectionException::because('length'),
            default => $facts,
        };
    }
}
