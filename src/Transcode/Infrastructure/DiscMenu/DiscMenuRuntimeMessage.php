<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

use App\Transcode\Application\DTO\DiscMenu\DiscMenuButton;
use LogicException;

/**
 * One protocol message of the disc menu runtime. The reader checked its fields against the
 * message type before handing it out, so a field of the wrong type is a programming error.
 */
final readonly class DiscMenuRuntimeMessage
{
    /**
     * @param array<string, mixed> $fields
     * @param string               $actionPayload an overlay's second image, with the selected button activated
     */
    public function __construct(
        public string $type,
        public array $fields,
        public string $payload = '',
        public string $actionPayload = '',
    ) {
    }

    public function integer(string $field): int
    {
        $value = $this->fields[$field] ?? null;

        return is_int($value) ? $value : throw new LogicException(sprintf('Field %s is not an integer.', $field));
    }

    public function optionalInteger(string $field): ?int
    {
        return ($this->fields[$field] ?? null) === null ? null : $this->integer($field);
    }

    public function optionalBoolean(string $field): ?bool
    {
        $value = $this->fields[$field] ?? null;

        return $value === null || is_bool($value) ? $value : throw new LogicException(sprintf('Field %s is not a boolean.', $field));
    }

    public function optionalNumber(string $field): ?float
    {
        $value = $this->fields[$field] ?? null;

        return match (true) {
            $value === null => null,
            is_int($value), is_float($value) => (float) $value,
            default => throw new LogicException(sprintf('Field %s is not a number.', $field)),
        };
    }

    public function text(string $field): string
    {
        $value = $this->fields[$field] ?? null;

        return is_string($value) ? $value : throw new LogicException(sprintf('Field %s is not a string.', $field));
    }

    public function optionalText(string $field): ?string
    {
        $value = $this->fields[$field] ?? null;

        return $value === null ? null : $this->text($field);
    }

    /** @return list<int> */
    public function integers(string $field): array
    {
        $values = $this->fields[$field] ?? null;
        if (!is_array($values) || !array_is_list($values)) {
            throw new LogicException(sprintf('Field %s is not a list.', $field));
        }

        return array_map(
            static fn (mixed $value): int => is_int($value) ? $value : throw new LogicException(sprintf('Field %s holds a non-integer.', $field)),
            $values,
        );
    }

    /** @return list<DiscMenuButton> */
    public function buttons(): array
    {
        $buttons = $this->fields['buttons'] ?? null;
        if (!is_array($buttons) || !array_is_list($buttons)) {
            throw new LogicException('Field buttons is not a list.');
        }

        return array_map(static function (mixed $button): DiscMenuButton {
            $rectangle = new self('button', is_array($button) ? $button : []);

            return new DiscMenuButton(
                $rectangle->integer('number'),
                $rectangle->integer('x1'),
                $rectangle->integer('y1'),
                $rectangle->integer('x2'),
                $rectangle->integer('y2'),
            );
        }, $buttons);
    }
}
