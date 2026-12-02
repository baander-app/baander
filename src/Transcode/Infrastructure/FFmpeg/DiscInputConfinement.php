<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use InvalidArgumentException;

/**
 * Runs an FFmpeg or ffprobe command whose input is a disc title under the disc runtime's `confine`
 * mode. FFmpeg's DVD demuxer and Blu-ray protocol open the backup's members by name and follow
 * symbolic links, after the scan and the play-time resolution have checked them. The mode pins the
 * resolved backup path, refusing it when any component has become a link, and runs the command in a
 * Landlock domain that reads only beneath it and writes only into the output directories, so a
 * member swapped for a link to another library's file is refused when FFmpeg opens it. Without
 * Landlock the mode refuses to run the command. A command on a library file runs as given.
 */
final class DiscInputConfinement
{
    /**
     * @param non-empty-list<string> $command the FFmpeg or ffprobe command, executable first
     * @param list<string> $writableDirectories the directories the command writes its output into
     * @return non-empty-list<string>
     */
    public static function command(array $command, VideoSourceInput $source, array $writableDirectories = []): array
    {
        if (!$source->isDisc()) {
            return $command;
        }
        $grants = ['--read', self::absolute($source->path)];
        foreach (array_unique($writableDirectories) as $directory) {
            array_push($grants, '--write', self::absolute($directory));
        }

        return [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', ...$grants, '--', ...$command];
    }

    private static function absolute(string $path): string
    {
        return str_starts_with($path, '/') ? $path : throw new InvalidArgumentException('A confined disc command takes absolute paths.');
    }
}
