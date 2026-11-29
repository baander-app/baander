<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Service\VideoName;

use App\Catalog\Domain\ValueObject\VideoName\Sidecar;
use App\Catalog\Domain\ValueObject\VideoName\SidecarKind;
use App\Catalog\Domain\ValueObject\VideoName\SubtitleSidecarName;
use App\Shared\Domain\ValueObject\SubtitleLanguage;

final class SidecarName
{
    public function subtitleFor(string $videoPath, string $sidecarPath): ?SubtitleSidecarName
    {
        if (dirname($videoPath) !== dirname($sidecarPath)) {
            return null;
        }
        $extension = strtolower(pathinfo($sidecarPath, PATHINFO_EXTENSION));
        $codec = match ($extension) {
            'srt' => 'subrip', 'ass' => 'ass', 'vtt' => 'webvtt',
            default => null,
        };
        if ($codec === null) {
            return null;
        }
        $videoStem = pathinfo($videoPath, PATHINFO_FILENAME);
        $stem = pathinfo($sidecarPath, PATHINFO_FILENAME);
        if ($stem === $videoStem) {
            return new SubtitleSidecarName($codec);
        }
        if (!str_starts_with($stem, $videoStem . '.')) {
            return null;
        }
        $tokens = explode('.', substr($stem, strlen($videoStem) + 1));
        $language = 'und';
        $forced = false;
        $sdh = false;
        foreach (array_reverse($tokens) as $token) {
            $token = strtolower($token);
            if ($token === 'forced' && !$forced) {
                $forced = true;
            } elseif (in_array($token, ['sdh', 'cc'], true) && !$sdh) {
                $sdh = true;
            } elseif ($language === 'und' && preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/D', $token) === 1) {
                $language = SubtitleLanguage::normalize($token);
            } else {
                return null;
            }
        }

        return new SubtitleSidecarName($codec, $language, $forced, $sdh);
    }

    public function parse(string $relativePath): ?Sidecar
    {
        $name = pathinfo($relativePath, PATHINFO_FILENAME);
        $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        if ($extension === 'nfo') {
            return match (strtolower($name)) {
                'tvshow' => new Sidecar(SidecarKind::SeriesNfo),
                'season' => new Sidecar(SidecarKind::SeasonNfo),
                'movie' => new Sidecar(SidecarKind::MovieNfo),
                default => new Sidecar(SidecarKind::VideoNfo, videoStem: $name),
            };
        }
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return null;
        }
        if (preg_match('/^season(?:(\d+)|-specials)-poster$/iD', $name, $match) === 1) {
            return new Sidecar(SidecarKind::SeasonPoster, isset($match[1]) ? (int) $match[1] : 0);
        }
        if (preg_match('/^(.+)-thumb$/iD', $name, $match) === 1) {
            return new Sidecar(SidecarKind::VideoThumbnail, videoStem: $match[1]);
        }

        return match (strtolower($name)) {
            'poster', 'folder' => new Sidecar(SidecarKind::Poster),
            'fanart', 'backdrop' => new Sidecar(SidecarKind::Backdrop),
            default => null,
        };
    }
}
