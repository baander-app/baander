<?php

declare(strict_types=1);

namespace Baander\Core;

/**
 * Looks at a media folder where it is mounted, as the user that serves it, and says with what to
 * do why it may not be there (`misplaced()`), why it cannot be read now (`problem()`), or what in
 * it nobody meant to share (`contents()`). `bin/check-media-folders.php` runs it in the application
 * image, which has neither Composer's autoloader nor PHP's shared extensions then.
 *
 * @phpstan-type Mount array{root:string,type:string,options:list<string>}
 */
final readonly class MediaFolderProbe
{
    /** The script's exit status when a folder cannot be read; it can be readable again later. */
    public const int REFUSED = 3;
    /** The script's exit status when the folder may not be mounted at all. Any other failure says nothing about it. */
    public const int FORBIDDEN = 4;

    /** The search for keys and sockets reads every directory at the top of the folder, which can take long on a network share. */
    private const float SEARCH_SECONDS = 10.0;

    /** File systems whose files have the owner that the mount options give them. */
    private const array OWNED_BY_THE_MOUNT = ['vfat', 'exfat', 'ntfs', 'ntfs3', 'fuseblk', 'cifs', 'smb3'];

    /** File systems on which the kernel reports a path of another computer, or of a program. */
    private const string FOREIGN_PATHS = '/\A(?:nfs|cifs|smb|9p|fuse)/';

    /** @param list<int> $groups */
    public function __construct(
        private int $user,
        private array $groups,
        private string $directory = MediaFolders::DIRECTORY,
        private string $process = '/proc/self',
    ) {}

    public static function current(): self
    {
        return new self(posix_geteuid(), [posix_getegid(), ...(posix_getgroups() ?: [])]);
    }

    /**
     * Whether a link on the host led Docker to a place that the path of the folder does not show,
     * and that no media folder may name. Docker reports only the path it was given, while the kernel
     * reports the path within the file system, or within the drive of a Btrfs subvolume. Another name
     * there proves no link: a folder can be mounted under a new name, and a share from its subfolder.
     *
     * @param string $folder the folder's path on the host
     */
    public function misplaced(string $name, string $folder): ?string
    {
        $mount = $this->mount($name);
        $option = array_find($mount['options'], static fn(string $option): bool => str_starts_with($option, 'subvol=')) ?? 'subvol=';
        $subvolume = substr($option, strlen('subvol='));
        $top = rtrim(self::unescaped($subvolume), '/');
        $path = str_starts_with($mount['root'] . '/', $top . '/') ? substr($mount['root'], strlen($top)) : $mount['root'];
        if (($path !== '' && str_ends_with($folder, $path)) || preg_match(self::FOREIGN_PATHS, $mount['type']) === 1) {
            return null;
        }
        // Distributions mount /home and /var from subvolumes such as "@home", "home" or "@/var".
        $parent = preg_match('~/@?(home|var)\z~', $top, $match) === 1 ? '/' . $match[1] : '';
        $place = MediaFolders::placeProblem($parent . $path);
        $hidden = str_contains($path, '/.');

        return $place === null && !$hidden
            ? null
            : sprintf('%s leads to another folder. %s', $folder, MediaFolders::printable($place ?? $path . ' is hidden, and programs keep keys and passwords in hidden folders. Name the folder with your media itself.'));
    }

    /**
     * Why Bånder cannot read the folder mounted under this name, or null.
     *
     * @param string $folder the folder's path on the host
     */
    public function problem(string $name, string $folder): ?string
    {
        $mount = $this->mount($name);
        $path = $this->directory . '/' . $name;
        $status = @stat($path);
        if ($status !== false && ($status['mode'] & 0170000) !== 0040000) {
            return sprintf('%s is a file, not a folder. Name the folder that holds your media.', $folder);
        }
        // scandir() would report twice, the second time with whatever errno holds by then.
        error_clear_last();
        $listing = @opendir($path);
        if ($listing === false) {
            return $this->accessProblem($folder, $mount, $status, error_get_last()['message'] ?? '');
        }
        closedir($listing);

        return self::names(@scandir($path) ?: []) === []
            ? sprintf('%s is empty. If your media are on a drive or a network share, it is not mounted: mount it, for example with: sudo mount -a. If the folder is empty on purpose, put a file named empty.txt into it: touch %s', $folder, self::quoted($folder . '/empty.txt'))
            : null;
    }

    /**
     * What the folder mounted under this name holds that no media folder should, at its top or one
     * level below, or null.
     *
     * @param string $folder the folder's path on the host
     */
    public function contents(string $name, string $folder): ?string
    {
        $path = $this->directory . '/' . $name;
        $entries = self::names(@scandir($path) ?: []);
        $deadline = hrtime(true) / 1e9 + self::SEARCH_SECONDS;
        $found = self::privateEntry($path, $entries);
        foreach ($entries as $entry) {
            if ($found !== null || hrtime(true) / 1e9 > $deadline) {
                break;
            }
            $directory = $path . '/' . $entry;
            if (is_dir($directory) && !is_link($directory)) {
                $found = self::privateEntry($directory, self::names(@scandir($directory) ?: []));
            }
        }
        if ($found === null) {
            return null;
        }
        [$what, $where] = $found;

        return sprintf('%s holds %s, in %s. Name a folder that holds only your media.', $folder, $what, MediaFolders::printable($folder . substr($where, strlen($path))));
    }

    /** Whether Docker or the kernel cannot keep a drive mounted inside a folder read-only. */
    public static function unprotected(string $folder, string $message): bool
    {
        return preg_match('/bind-recursive|recursive(?:ly)? read-?only|\brro\b/i', str_replace($folder, '', $message)) === 1;
    }

    /** Why Docker could not mount the folder, with what to do, from Docker's own message. */
    public static function dockerProblem(string $folder, string $message): string
    {
        $lines = array_map(trim(...), explode("\n", $message));
        $said = array_find($lines, static fn(string $line): bool => $line !== '') ?? 'nothing';

        return match (true) {
            str_contains($message, 'bind source path does not exist') => sprintf('There is no folder %s. If it is on a drive or a network share, mount that first, for example with: sudo mount -a', $folder),
            self::unprotected($folder, $message) => sprintf('Docker or Linux on this computer is too old to keep a drive inside %s safe from changes. Update Docker to version 25 or newer and Linux to version 5.12 or newer.', $folder),
            str_contains($message, 'permission denied') => sprintf('Docker may not open %s, because only the user who mounted it may. Mount the drive or share with the option allow_other.', $folder),
            default => sprintf('Docker cannot open %s. It says: %s', $folder, MediaFolders::printable($said)),
        };
    }

    public static function timeoutProblem(string $folder): string
    {
        return sprintf('%s does not answer. If it is on a network share, check that the computer that shares it is switched on; then mount the share again.', $folder);
    }

    /** The path as a shell reads it. PHP's own escapeshellarg() drops letters such as ü in the image's locale. */
    private static function quoted(string $path): string
    {
        return "'" . str_replace("'", "'\\''", $path) . "'";
    }

    /**
     * @param list<string> $entries
     * @return list<string>
     */
    private static function names(array $entries): array
    {
        return array_diff($entries, ['.', '..']) |> array_values(...);
    }

    /** @return Mount what `/proc/self/mountinfo` says of the last mount under this name */
    private function mount(string $name): array
    {
        $path = $this->directory . '/' . $name;
        $found = null;
        foreach (file($this->process . '/mountinfo', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$mount, $fileSystem] = array_pad(explode(' - ', $line, 2), 2, '');
            $fields = explode(' ', $mount);
            [$type, , $options] = array_pad(explode(' ', $fileSystem, 3), 3, '');
            if (self::unescaped($fields[4] ?? '') === $path) {
                $found = ['root' => self::unescaped($fields[3]), 'type' => $type, 'options' => explode(',', $options)];
            }
        }

        return $found ?? throw new \RuntimeException('Nothing is mounted at ' . $path . '.');
    }

    /** The kernel writes white space and backslashes in paths as octal escapes. */
    private static function unescaped(string $field): string
    {
        return (string) preg_replace_callback('/\\\\([0-7]{3})/', static fn(array $match): string => chr((int) octdec($match[1])), $field);
    }

    /**
     * @param Mount $mount
     * @param array<array-key,int>|false $status
     */
    private function accessProblem(string $folder, array $mount, array|false $status, string $error): string
    {
        if (!str_ends_with($error, 'Permission denied')) {
            $reason = strrchr($error, ':');

            return sprintf('%s cannot be read%s. Check that its drive or share is connected and switched on, then mount it again.', $folder, $reason === false ? '' : ' (' . trim($reason, ': ') . ')');
        }
        if ($status !== false && !$this->mayList($status)) {
            return sprintf('Bånder reads your media as the user with the number %d, and %s is closed to that user. ', $this->user, $folder) . match (true) {
                in_array($mount['type'], self::OWNED_BY_THE_MOUNT, true) => sprintf('Mount the drive or share with the options uid=%d,gid=%d.', $this->user, $this->groups[0] ?? $this->user),
                str_starts_with($mount['type'], 'nfs') => 'Let that user read the folder on the computer that shares it.',
                // An access list entry for the owner itself has no effect.
                $status['uid'] === $this->user => 'Open it for reading with: sudo chmod -R u+rX ' . self::quoted($folder),
                default => sprintf('Open it for reading with: sudo setfacl -R -m u:%1$d:rX,d:u:%1$d:rX %2$s', $this->user, self::quoted($folder)),
            };
        }
        if ($this->confined()) {
            return sprintf('SELinux, which protects this computer, keeps Bånder out of %s. ', $folder) . (in_array('seclabel', $mount['options'], true)
                ? 'Let Bånder read it with: sudo chcon -R -t container_file_t ' . self::quoted($folder)
                : 'Mount the drive or share with the option context=system_u:object_r:container_file_t:s0.');
        }

        return str_starts_with($mount['type'], 'fuse')
            ? sprintf('Only the user who mounted %s may open it. Mount the drive or share with the option allow_other.', $folder)
            : sprintf('Bånder reads your media as the user with the number %1$d, and %2$s is closed to that user. This command shows who may open it: getfacl %3$s', $this->user, $folder, self::quoted($folder));
    }

    /** @param array<array-key,int> $status */
    private function mayList(array $status): bool
    {
        $needed = match (true) {
            $status['uid'] === $this->user => 0500,
            in_array($status['gid'], $this->groups, true) => 0050,
            default => 0005,
        };

        return ($status['mode'] & $needed) === $needed;
    }

    /** Whether SELinux confines this process. AppArmor's profile names have no fields. */
    private function confined(): bool
    {
        return preg_match('/\A[^:\s]+:[^:\s]+:container_t:/', (string) @file_get_contents($this->process . '/attr/current')) === 1;
    }

    /**
     * @param list<string> $entries
     * @return array{string,string}|null what the directory holds that no media folder should, and where
     */
    private static function privateEntry(string $directory, array $entries): ?array
    {
        $names = array_flip($entries);
        $socket = array_find($entries, static fn(string $entry): bool => @filetype($directory . '/' . $entry) === 'socket');

        return match (true) {
            isset($names['.ssh']) => ['private keys', $directory . '/.ssh'],
            isset($names['.gnupg']) => ['private keys', $directory . '/.gnupg'],
            isset($names['etc']) && @file_exists($directory . '/etc/passwd') => ['an operating system with its users', $directory . '/etc/passwd'],
            isset($names['volumes']) && (isset($names['overlay2']) || isset($names['containers'])) => ['Docker\'s own data', $directory . '/volumes'],
            $socket !== null => ['a socket, through which a program on this computer can be controlled', $directory . '/' . $socket],
            default => null,
        };
    }
}
