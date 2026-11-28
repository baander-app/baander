<?php

declare(strict_types=1);

namespace App\Catalog\Application\Outro;

use App\Catalog\Application\Model\IntroPlacement;

final class OutroEvidence
{
    public static function hash(IntroPlacement $placement): string
    {
        $members = $placement->fileEpisodes;
        usort($members, static fn (array $a, array $b): int => strcmp($a['episodeId'], $b['episodeId']));

        return hash('sha256', json_encode([
            $placement->placementId->toString(), $placement->episodeId->toString(),
            $placement->videoId->toString(), $placement->fileHash, $placement->path,
            $placement->durationMs, $placement->probe, $members,
        ], JSON_THROW_ON_ERROR));
    }
}
