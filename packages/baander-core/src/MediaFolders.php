<?php

declare(strict_types=1);

namespace Baander\Core;

/**
 * The rule for folders of the host that a deployment mounts read-only as media, each under the
 * slug of its library. It judges names and paths alone: whether a folder exists, is a link or can
 * be read shows only where it is mounted, to {@see MediaFolderProbe}.
 *
 * `problem()` and `problems()` judge a new configuration. `mountProblem()` judges what is already
 * saved, for worker admission and retirement. It refuses only what a deployment could never mount,
 * so a place added to the list of refused ones cannot keep a running deployment from being stopped.
 */
final class MediaFolders
{
    /** Where web and the workers mount the folders, each below its own name. */
    public const string DIRECTORY = '/media';

    private const int LONGEST_PATH_BYTES = 4096;
    private const int LONGEST_NAME_BYTES = 255;

    /** What the folders may take of the 8192 bytes of a worker manifest, which holds all other settings in the rest. */
    public const int MANIFEST_BYTES = 5120;

    /** Separators and quotes of Docker's mount arguments, and the escape character of an environment file. */
    private const array REFUSED_CHARACTERS = [',' => 'a comma', ':' => 'a colon', '"' => 'a double quotation mark', '\\' => 'a backslash'];

    private const array SYSTEM_DIRECTORIES = ['/bin', '/boot', '/dev', '/etc', '/proc', '/sbin', '/sys', '/sysroot', '/usr', '/var'];

    /**
     * The runtime of the operator container, which mounts each folder at its path on the host, or an
     * empty placeholder there when it retires workers.
     */
    private const array OPERATOR_PATHS = ['/operator', '/var/run/docker.sock', '/run/docker.sock', '/etc', '/proc', '/sys', '/dev', '/bin', '/sbin', '/usr', '/lib', '/lib64'];

    /**
     * Why these folders cannot be the media folders of a new configuration, by the name of each
     * refused one. Of two folders that overlap, the later one is refused, and of too many folders
     * the first one that no longer fits.
     *
     * @param array<array-key,string> $folders by name
     * @param array<string,string> $owners directories that no media folder may share, by whose files they hold
     * @return array<array-key,string>
     */
    public static function problems(array $folders, string $applicationRoot, array $owners = []): array
    {
        $problems = [];
        $accepted = [];
        $bytes = 0;
        foreach ($folders as $name => $folder) {
            $problem = self::nameProblem((string) $name)
                ?? self::problem($folder, $applicationRoot)
                ?? self::ownerProblem($folder, $owners)
                ?? self::overlapProblem($folder, $accepted);
            if ($problem !== null) {
                $problems[$name] = $problem;
                continue;
            }
            $bytes += self::manifestBytes([$name => $folder]);
            if ($bytes > self::MANIFEST_BYTES) {
                $problems[$name] = sprintf('Only %d of the %d media folders fit, up to the one before %s. Name fewer folders, for example one folder that holds several of them.', count($accepted), count($folders), $folder);
                break;
            }
            $accepted[] = $folder;
        }

        return $problems;
    }

    /** Why a media folder cannot have this name, or null. The name is a directory in the containers and a library's slug. */
    public static function nameProblem(string $name): ?string
    {
        return strlen($name) <= self::LONGEST_NAME_BYTES && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $name) === 1
            ? null
            : sprintf('The name "%s" cannot be used for a media folder. Use lowercase letters and digits, with single hyphens between them, for example my-music.', self::printable($name));
    }

    /**
     * The folders as media mounts of web and the workers.
     *
     * @param array<array-key,string> $folders by name
     * @return list<array{source:string,target:string,role:string,readOnly:bool}>
     */
    public static function mounts(array $folders): array
    {
        $mounts = [];
        foreach ($folders as $name => $folder) {
            $mounts[] = ['source' => $folder, 'target' => self::DIRECTORY . '/' . $name, 'role' => 'source', 'readOnly' => true];
        }

        return $mounts;
    }

    /**
     * What `docker run` or `docker create` takes to mount a folder so that nothing in it can be
     * written, file systems mounted inside it included.
     */
    public static function mountArgument(string $folder, string $target): string
    {
        return 'type=bind,src=' . $folder . ',dst=' . $target . ',readonly,bind-propagation=rprivate,bind-recursive=readonly';
    }

    /**
     * Whether a container was created with the folder mounted that way. Docker's `Mounts` reports
     * the bind as read-only although a file system mounted inside its source stays writable; only
     * the request in `HostConfig.Mounts` says that the kernel had to make those read-only as well.
     */
    public static function mountedReadOnly(string $folder, string $target, mixed $requests): bool
    {
        $request = is_array($requests)
            ? array_find($requests, static fn(mixed $request): bool => is_array($request) && ($request['Target'] ?? null) === $target)
            : null;
        $options = $request['BindOptions'] ?? null;

        return is_array($options) && ($request['Type'] ?? null) === 'bind' && ($request['Source'] ?? null) === $folder
            && ($request['ReadOnly'] ?? null) === true && ($options['Propagation'] ?? null) === 'rprivate'
            && ($options['ReadOnlyForceRecursive'] ?? null) === true
            && ($options['ReadOnlyNonRecursive'] ?? false) === false && ($options['NonRecursive'] ?? false) === false;
    }

    /** Text that a terminal prints without acting on it. */
    public static function printable(string $text): string
    {
        return preg_replace('/\p{Cc}/u', '?', $text) ?? (string) preg_replace('/[^\x20-\x7e]/', '?', $text);
    }

    /** Why this folder cannot be a media folder of a new configuration, with what to do, or null. */
    public static function problem(string $folder, string $applicationRoot): ?string
    {
        return self::pathProblem($folder)
            ?? self::endingProblem($folder)
            ?? self::placeProblem($folder)
            ?? self::operatorProblem($folder, $applicationRoot);
    }

    /** Why a saved folder can be neither mounted nor retired, with what to do, or null. */
    public static function mountProblem(string $folder, string $applicationRoot): ?string
    {
        return self::pathProblem($folder) ?? self::operatorProblem($folder, $applicationRoot);
    }

    /** Whether two full paths without dot segments are one directory, or one lies inside the other. */
    public static function overlap(string $first, string $second): bool
    {
        return self::within($first, $second) || self::within($second, $first);
    }

    private static function within(string $folder, string $directory): bool
    {
        return str_starts_with($folder . '/', rtrim($directory, '/') . '/');
    }

    private static function pathProblem(string $folder): ?string
    {
        $characters = array_keys(self::REFUSED_CHARACTERS) |> implode(...);
        $refused = strpbrk($folder, $characters);

        return match (true) {
            $folder === '' => 'A media folder has no path. Write its full path, for example /srv/music.',
            strlen($folder) > self::LONGEST_PATH_BYTES => sprintf('The path of a media folder is longer than %d bytes. Choose a folder with a shorter path.', self::LONGEST_PATH_BYTES),
            preg_match('//u', $folder) !== 1 => sprintf('The name of %s is not UTF-8 text. Rename the folder.', self::printable($folder)),
            preg_match('/\p{Cc}/u', $folder) === 1 => sprintf('The name of %s contains a control character, such as a line break. Rename the folder.', self::printable($folder)),
            $refused !== false => sprintf('The name of %s contains %s, which Bånder cannot pass on to Docker. Rename the folder.', $folder, self::REFUSED_CHARACTERS[$refused[0]]),
            !str_starts_with($folder, '/') => sprintf('%s is not a full path. Write it from the first slash on, for example /srv/music.', $folder),
            $folder === '/' => '/ is the whole computer, with its keys and passwords. Name the folder with your media, for example /srv/music.',
            str_ends_with($folder, '/') => sprintf('Write %s without the slash at the end.', $folder),
            preg_match('~/\.{0,2}(?:/|\z)~', $folder) === 1 => sprintf('%s contains ".", ".." or a double slash. Write the path that the command realpath prints for the folder.', $folder),
            default => null,
        };
    }

    /** Docker refuses a mount whose source ends in white space. */
    private static function endingProblem(string $folder): ?string
    {
        return preg_match('/\p{Z}\z/u', $folder) === 1
            ? sprintf('The name of %s ends with a space, which Docker refuses. Rename the folder.', $folder)
            : null;
    }

    /** Why no media folder may lie at this path, whatever else holds, with what to do, or null. */
    public static function placeProblem(string $folder): ?string
    {
        if (preg_match('~\A((?:/var)?/home)(?:/([^/]+))?(?:/([^/]+))?(?:/|\z)~', $folder, $home) === 1) {
            return self::homeProblem($folder, $home[1], $home[2] ?? null, $home[3] ?? null);
        }

        return match (true) {
            preg_match('~\A/(?:run/media/[^/]+/|var/mnt/|var/srv(?:/|\z))~', $folder) === 1 => null,
            self::within($folder, '/run/media') => sprintf('%s can hold several drives. Name one drive, or a folder on it, for example /run/media/anna/Music.', $folder),
            $folder === '/var/mnt' => '/var/mnt can hold several drives. Name one drive, or a folder on it, for example /var/mnt/music.',
            self::within($folder, '/run') => sprintf('%s is where running programs keep their sockets. Mount the drive or the network share at a path of its own, for example /mnt/music, and name that.', $folder),
            self::within($folder, '/root') => sprintf('%s belongs to the home of the administrator, with private files such as keys and passwords. Put your media in a folder of its own, for example /srv/music, and name that.', $folder),
            self::within($folder, '/tmp') => sprintf('%s is for temporary files, which the system deletes, and for sockets. Put your media in a folder of its own, for example /srv/music, and name that.', $folder),
            array_any(self::SYSTEM_DIRECTORIES, static fn(string $directory): bool => self::within($folder, $directory)),
            preg_match('~\A/lib(?:exec|x?[0-9]+)?(?:/|\z)~', $folder) === 1 => sprintf('%s belongs to the operating system. Put your media in a folder of its own, for example /srv/music, and name that.', $folder),
            default => null,
        };
    }

    private static function homeProblem(string $folder, string $homes, ?string $user, ?string $entry): ?string
    {
        return match (true) {
            $user === null => sprintf('%s holds the homes of all users. Name the folder with your media, for example %s/anna/Music.', $folder, $homes),
            $entry === null => sprintf('%s is a whole home, with private files such as keys and passwords. Name the folder with your media, for example %s/Music.', $folder, $folder),
            str_starts_with($entry, '.') => sprintf('%s is in a hidden folder of a home, where programs keep keys and passwords. Name the folder with your media, for example %s/%s/Music.', $folder, $homes, $user),
            default => null,
        };
    }

    private static function operatorProblem(string $folder, string $applicationRoot): ?string
    {
        $reserved = array_find([$applicationRoot, ...self::OPERATOR_PATHS], static fn(string $path): bool => self::overlap($folder, $path));

        return $reserved === null
            ? null
            : sprintf('%s cannot be a media folder, because Bånder\'s own containers use %s. Put your media in another folder, for example /srv/music, and name that.', $folder, $reserved);
    }

    /** @param array<string,string> $owners */
    private static function ownerProblem(string $folder, array $owners): ?string
    {
        $owner = array_find_key($owners, static fn(string $directory): bool => self::overlap($folder, $directory));

        return $owner === null
            ? null
            : sprintf('%s cannot be a media folder, because %s keeps its files in %s. Name a folder that neither holds that one nor lies in it.', $folder, $owner, $owners[$owner]);
    }

    /**
     * The room these folders take in a worker manifest, which is written as indented JSON.
     *
     * @param array<array-key,string> $folders
     */
    private static function manifestBytes(array $folders): int
    {
        return json_encode(['mediaMounts' => self::mounts($folders)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) |> strlen(...);
    }

    /** @param list<string> $accepted */
    private static function overlapProblem(string $folder, array $accepted): ?string
    {
        $other = array_find($accepted, static fn(string $other): bool => self::overlap($folder, $other));

        return match (true) {
            $other === null => null,
            $other === $folder => sprintf('%s is named twice. Name it once.', $folder),
            default => sprintf('%s and %s overlap: one lies inside the other. Name only one of them.', $folder, $other),
        };
    }
}
