<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

/**
 * @phpstan-type DiscChapter array{number: int, start: float, end: float}
 * @phpstan-type DiscEntryPoint array{search: float, start: float}
 * @phpstan-type BlurayEntryPoint array{offset: int, start: float}
 * @phpstan-type DiscTitle array{key: string, number: int, duration: float, chapters: list<DiscChapter>, entryPoints?: list<DiscEntryPoint>|list<BlurayEntryPoint>, keyframeGap?: float, linear?: bool}
 * @phpstan-type DiscProbeMetadata array{format: 'dvd'|'bluray', titles: list<DiscTitle>}
 */
interface DiscProbePortInterface
{
    /**
     * @param 'dvd'|'bluray'|null $format Null inspects an ISO of unknown format.
     * @return DiscProbeMetadata|null
     */
    public function probe(string $libraryRoot, string $relativePath, ?string $format): ?array;
}
