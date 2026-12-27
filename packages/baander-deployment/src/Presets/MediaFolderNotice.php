<?php

declare(strict_types=1);

namespace Baander\Deployment\Presets;

/** What the operator is told of media folders. */
final class MediaFolderNotice
{
    /**
     * @param array<array-key,string> $problems why, and what to do, by the folders' names
     * @param \Closure(string): string $removal how to give up the folder with this name for good
     */
    public static function refused(array $problems, \Closure $removal): string
    {
        return 'Bånder did not start, because of its media folders:' . self::list($problems, $removal);
    }

    /**
     * @param array<array-key,string> $problems why, and what to do, by the folders' names
     * @param \Closure(string): string $removal how to give up the folder with this name for good
     */
    public static function leftOut(array $problems, \Closure $removal): string
    {
        return 'Bånder runs without these media folders for now, and their libraries keep their titles:' . self::list($problems, $removal);
    }

    /** @param array<array-key,string> $warnings */
    public static function warnings(array $warnings): string
    {
        return 'Bånder reads these media folders, but look at what they hold:' . "\n- " . implode("\n- ", $warnings);
    }

    /** For a configuration file, which names the folders in `mediaFolders`. */
    public static function removalFromConfiguration(string $name): string
    {
        return 'remove "' . $name . '" from mediaFolders in the configuration';
    }

    /**
     * @param array<array-key,string> $problems
     * @param \Closure(string): string $removal
     */
    private static function list(array $problems, \Closure $removal): string
    {
        $lines = '';
        foreach ($problems as $name => $problem) {
            // On a line of its own: the problem can end with a command to copy.
            $lines .= "\n- " . $problem . "\n  If you no longer want this folder, " . $removal((string) $name) . '.';
        }

        return $lines;
    }
}
