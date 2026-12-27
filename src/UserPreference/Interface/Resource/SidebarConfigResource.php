<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\UserPreference\Domain\Model\SidebarConfig;
use App\UserPreference\Domain\Model\SidebarSection;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'mediaType' => new OA\Schema(type: 'string'),
        'sections' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'id' => new OA\Schema(type: 'string'),
                    'label' => new OA\Schema(type: 'string'),
                    'type' => new OA\Schema(type: 'string'),
                    'items' => new OA\Schema(
                        type: 'array',
                        items: new OA\Schema(
                            type: 'object',
                            properties: [
                                'id' => new OA\Schema(type: 'string'),
                                'type' => new OA\Schema(type: 'string'),
                                'label' => new OA\Schema(type: 'string'),
                                'icon' => new OA\Schema(type: 'string'),
                                'config' => new OA\Schema(type: 'object'),
                            ],
                            required: ['id', 'type', 'label', 'icon', 'config'],
                        ),
                    ),
                ],
                required: ['id', 'label', 'type', 'items'],
            ),
        ),
        'updatedAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['mediaType', 'sections', 'updatedAt'],
    component: 'SidebarConfigResource',
)]
final class SidebarConfigResource extends AbstractResource
{
    /**
     * @return array{mediaType: string, sections: list<array{id: string, label: string, type: string, items: list<array<string, mixed>>}>, updatedAt: string}
     */
    public static function from(mixed $source): array
    {
        assert($source instanceof SidebarConfig);

        return [
            'mediaType' => $source->getMediaType(),
            'sections' => array_map(static fn (SidebarSection $section): array => $section->toArray(), $source->getSections()),
            'updatedAt' => $source->getState()->updatedAt->format(\DateTimeInterface::ATOM),
        ];
    }
}
