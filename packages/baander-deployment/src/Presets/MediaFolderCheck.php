<?php

declare(strict_types=1);

namespace Baander\Deployment\Presets;

use Baander\Configuration\ApplicationLayout;
use Baander\Containers\Docker\Client;
use Baander\Core\MediaFolderProbe;
use Baander\Core\MediaFolders;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\ProcessResult;

/**
 * Judges the media folders of a new configuration. Only a container sees them as the server will:
 * this process may itself run in one that shows none of the host's folders.
 */
final readonly class MediaFolderCheck
{
    public const string SCRIPT = 'bin/check-media-folders.php';

    /** A drive that has to spin up, or a network share that wakes its computer, answers within this time. */
    private const float SECONDS = 60.0;

    public function __construct(private Client $docker, private string $image, private ApplicationLayout $layout) {}

    /**
     * A folder that the deployment had before may be missing now: its drive can be off, and the
     * server is of use without it. A new one is refused, so that whoever added it learns why.
     *
     * @param array<array-key,string> $folders by name
     * @param array<array-key,string> $saved the folders of the deployment so far, by name
     * @param array<string,string> $owners directories that no media folder may share, by whose files they hold
     */
    public function findings(array $folders, array $saved, array $owners): MediaFolderFindings
    {
        $refused = MediaFolders::problems($folders, $this->layout->root, $owners);
        $unreadable = [];
        $warnings = [];
        // A path that the rule refuses can be one that Docker misreads.
        foreach (array_diff_key($folders, $refused) as $name => $folder) {
            $known = ($saved[$name] ?? null) === $folder;
            [$status, $text] = $this->look((string) $name, $folder, $known);
            if ($text === '') {
                continue;
            }
            match (true) {
                $status === 0 => $warnings[$name] = $text,
                $known && $status !== MediaFolderProbe::FORBIDDEN => $unreadable[$name] = $text,
                default => $refused[$name] = $text,
            };
        }

        return new MediaFolderFindings($refused, $unreadable, $warnings);
    }

    /**
     * Looks at a mounted folder as the server will see it: the final mount, the image's own user, no network and no capability.
     *
     * @return array{int,string} the script's exit status, and its reason or nothing
     */
    private function look(string $name, string $folder, bool $saved): array
    {
        $container = 'baander-media-folder-' . bin2hex(random_bytes(8));
        try {
            $result = $this->docker->run([
                'run', '--rm', '--pull', 'never', '--name', $container, '--no-healthcheck', '--cgroupns', 'private', '--network', 'none',
                '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--read-only',
                '--mount', MediaFolders::mountArgument($folder, MediaFolders::DIRECTORY . '/' . $name),
                '--entrypoint', 'php', $this->image, '-n', $this->layout->path(self::SCRIPT), 'mounted', ...($saved ? ['--saved'] : []), $name . '=' . $folder,
            ], timeout: self::SECONDS, check: false);
        } catch (CommandFailure $failure) {
            if ($failure->result?->timedOut !== true) {
                throw $failure;
            }
            $this->remove($container);

            return [MediaFolderProbe::REFUSED, MediaFolderProbe::timeoutProblem($folder)];
        }

        return match (true) {
            in_array($result->exitCode, [0, MediaFolderProbe::REFUSED, MediaFolderProbe::FORBIDDEN], true) => [$result->exitCode, trim($result->stdout)],
            self::scriptMissing($result) => [MediaFolderProbe::FORBIDDEN, 'The Bånder images are too old to check a media folder. Update them.'],
            default => [
                MediaFolderProbe::unprotected($folder, $result->stderr) ? MediaFolderProbe::FORBIDDEN : MediaFolderProbe::REFUSED,
                MediaFolderProbe::dockerProblem($folder, $result->stderr),
            ],
        };
    }

    /** PHP's answer when the image has no such file. */
    private static function scriptMissing(ProcessResult $result): bool
    {
        return str_contains($result->stdout . $result->stderr, 'Could not open input file');
    }

    /** A process that waits for a dead network share can keep its container; that must not hide the refusal. */
    private function remove(string $container): void
    {
        try {
            $this->docker->run(['container', 'rm', '--force', $container], timeout: 10, check: false);
        } catch (CommandFailure) {
        }
    }
}
