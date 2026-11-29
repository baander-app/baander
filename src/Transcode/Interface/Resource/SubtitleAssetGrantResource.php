<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Resource;

use OpenApi\Spec as OA;

#[OA\Schema(type: 'object', properties: [
    'url' => new OA\Schema(type: 'string'),
    'sig' => new OA\Schema(type: 'string'),
    'exp' => new OA\Schema(type: 'integer'),
    'revision' => new OA\Schema(type: 'string'),
    'sourceRevision' => new OA\Schema(type: 'string', description: 'Authorized source identity shared by this subtitle and its attached fonts'),
    'format' => new OA\Schema(type: 'string', enum: ['vtt', 'ass', 'font']),
    'mimeType' => new OA\Schema(type: 'string'),
], required: ['url', 'sig', 'exp', 'revision', 'sourceRevision', 'format', 'mimeType'])]
final readonly class SubtitleAssetGrantResource
{
    public function __construct(
        public string $url,
        public string $sig,
        public int $exp,
        public string $revision,
        public string $sourceRevision,
        public string $format,
        public string $mimeType,
    ) {}

    /** @param array{url: string, sig: string, exp: int, revision: string, sourceRevision: string, format: string, mimeType: string} $grant */
    public static function fromGrant(array $grant): self
    {
        return new self($grant['url'], $grant['sig'], $grant['exp'], $grant['revision'], $grant['sourceRevision'], $grant['format'], $grant['mimeType']);
    }
}
