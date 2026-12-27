<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Model;

final readonly class SidebarSection
{
    /** @param list<SidebarItem> $items */
    public function __construct(
        public string $id,
        public string $label,
        public array $items = [],
        public string $type = 'navigation',
    ) {
    }

    /** @return array{id: string, label: string, type: string, items: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'type' => $this->type,
            'items' => array_map(static fn (SidebarItem $item): array => $item->toArray(), $this->items),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            label: (string) ($data['label'] ?? ''),
            items: array_map(SidebarItem::fromArray(...), array_values($data['items'] ?? [])),
            type: (string) ($data['type'] ?? 'navigation'),
        );
    }
}
