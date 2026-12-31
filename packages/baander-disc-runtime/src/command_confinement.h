#ifndef BAANDER_DISC_COMMAND_CONFINEMENT_H
#define BAANDER_DISC_COMMAND_CONFINEMENT_H

/* Runs one command on untrusted input inside a Landlock domain: FFmpeg or ffprobe on a
 * disc backup, or one of the programs that read a document: a PDF, a comic, the picture
 * of a page of either, or what was unpacked of a book.
 * FFmpeg's DVD demuxer and Blu-ray protocol open disc members by name and follow
 * symbolic links. Landlock checks each open against the hierarchy of the inode the
 * name resolves to, so a member replaced by a link that leaves the pinned backup is
 * refused whenever the replacement happens.
 * A program for a document needs neither a device nor a socket nor a second process, so it
 * also gets the disc runtimes' syscall filter, which closes what Landlock leaves open on
 * some kernels, and limits for memory and file size.
 * The command keeps the launcher's process: execv replaces it in place. */

#include "confinement.h"

#include <dirent.h>
#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <linux/landlock.h>
#include <linux/openat2.h>
#include <stddef.h>
#include <stdio.h>
#include <string.h>
#include <sys/prctl.h>
#include <sys/resource.h>
#include <sys/stat.h>
#include <sys/syscall.h>
#include <unistd.h>

#define COMMAND_PATHS_MAX 8
#define COMMAND_READ (LANDLOCK_ACCESS_FS_READ_FILE | LANDLOCK_ACCESS_FS_READ_DIR)
#define COMMAND_WRITE (COMMAND_READ | LANDLOCK_ACCESS_FS_WRITE_FILE | LANDLOCK_ACCESS_FS_TRUNCATE \
    | LANDLOCK_ACCESS_FS_MAKE_REG | LANDLOCK_ACCESS_FS_REMOVE_FILE)
#define COMMAND_DEVICE (COMMAND_READ | LANDLOCK_ACCESS_FS_WRITE_FILE)
/* The rights Landlock accepts on a rule for a file rather than a directory. */
#define COMMAND_FILE_RIGHTS (LANDLOCK_ACCESS_FS_EXECUTE | LANDLOCK_ACCESS_FS_WRITE_FILE \
    | LANDLOCK_ACCESS_FS_READ_FILE | LANDLOCK_ACCESS_FS_TRUNCATE)

/* The private memory a program for a document may commit, and the size of a file it writes: a
 * page picture 2,400 pixels wide takes about 1 MB, and the text of an issue less. */
#define COMMAND_DOCUMENT_DATA_BYTES (512UL << 20)
#define COMMAND_DOCUMENT_FILE_BYTES (16UL << 20)
/* A page as it stands in a comic, as a PNG of 3,000 by 4,500 pixels takes about 25 MB, and a picture or
 * the whole text of a book. */
#define COMMAND_ARCHIVE_FILE_BYTES (64UL << 20)

#define COMMAND_BACKGROUND_NICENESS 19

/* A script reads its document in the write directory, where another program unpacked it. Its read
 * paths are its own code, so they can be folders; in all else it is held to the rules of a document. */
enum command_input { COMMAND_DISC, COMMAND_DOCUMENT, COMMAND_SCRIPT };

/* A caller that gives FFmpeg the picture of a page instead of a disc asks for the rules of a
 * document with this option. */
#define COMMAND_DOCUMENT_OPTION "--document"

struct command_program {
    const char *path;
    enum command_input input;
    /* Whether nobody waits for the program, so that it runs at the lowest CPU priority. */
    int background;
    /* The size of a file that the program writes for a document; 0 for COMMAND_DOCUMENT_FILE_BYTES. */
    rlim_t file_bytes;
};

/* What FFmpeg, its libraries and the VA-API drivers open besides the backup and the
 * output, traced in the worker image: programs, libraries, drivers and their data under
 * the merged /usr; the linker cache, time zone, name service and driver configuration
 * in /etc; GPU topology in /sys; and the overcommit setting and mount table in /proc.
 * The worker container recipe refuses media mounts beneath any of these. A process in
 * a Landlock domain cannot ptrace-access a process outside it, so another process's
 * environ, mem, maps and fd entries stay closed. Device access covers the standard
 * character devices, /dev/dri and the NVIDIA nodes, never the rest of /dev, which
 * holds shared memory. A missing path grants nothing. */
struct command_system_path {
    const char *path;
    __u64 access;
};

static const struct command_system_path command_disc_paths[] = {
    {"/usr", COMMAND_READ | LANDLOCK_ACCESS_FS_EXECUTE},
    {"/etc", COMMAND_READ},
    {"/proc", COMMAND_READ},
    {"/sys", COMMAND_READ},
    {"/dev/null", COMMAND_DEVICE},
    {"/dev/zero", COMMAND_DEVICE},
    {"/dev/full", COMMAND_DEVICE},
    {"/dev/random", COMMAND_DEVICE},
    {"/dev/urandom", COMMAND_DEVICE},
    {"/dev/dri", COMMAND_DEVICE},
};

/* What pdfinfo, pdftotext and pdftoppm open besides the document and the scratch folder,
 * traced in the CI image: the programs, libraries, encodings and fonts under /usr, the
 * linker cache, and fontconfig's configuration and cache. Tesseract has its language data
 * under /usr; it, the comic reader, FFmpeg on a picture and PHP without its settings need no
 * more than they do. */
static const struct command_system_path command_document_paths[] = {
    {"/usr", COMMAND_READ | LANDLOCK_ACCESS_FS_EXECUTE},
    {"/etc/ld.so.cache", COMMAND_READ},
    {"/etc/fonts", COMMAND_READ},
    {"/var/cache/fontconfig", COMMAND_READ},
    {"/dev/null", COMMAND_DEVICE},
};

static int command_add_rule(int ruleset, int path_fd, __u64 access)
{
    struct stat status;
    if (fstat(path_fd, &status) != 0) return 0;
    struct landlock_path_beneath_attr rule;
    memset(&rule, 0, sizeof(rule));
    rule.allowed_access = S_ISDIR(status.st_mode) ? access : access & COMMAND_FILE_RIGHTS;
    rule.parent_fd = path_fd;
    return syscall(SYS_landlock_add_rule, ruleset, LANDLOCK_RULE_PATH_BENEATH, &rule, 0) == 0;
}

/* A system path that does not exist grants nothing; any other failure refuses the
 * command rather than leaving its cause to the command's own error output. */
static int command_add_optional(int ruleset, int directory_fd, const char *path, int flags, __u64 access)
{
    int path_fd = openat(directory_fd, path, O_PATH | O_CLOEXEC | flags);
    if (path_fd < 0) return errno == ENOENT || errno == ENOTDIR;
    int added = command_add_rule(ruleset, path_fd, access);
    close(path_fd);
    return added;
}

/* The NVIDIA driver's nodes: nvidiactl, one per GPU, the UVM and modeset nodes and the
 * nvidia-caps directory. Anything else under those names, links included, is skipped. */
static int command_add_nvidia(int ruleset)
{
    DIR *devices = opendir("/dev");
    if (!devices) return errno == ENOENT;
    int added = 1;
    struct dirent *entry;
    while (added && (entry = readdir(devices)) != NULL) {
        struct stat status;
        if (strncmp(entry->d_name, "nvidia", 6) != 0
            || fstatat(dirfd(devices), entry->d_name, &status, AT_SYMLINK_NOFOLLOW) != 0
            || (!S_ISCHR(status.st_mode) && !S_ISDIR(status.st_mode))) {
            continue;
        }
        added = command_add_optional(ruleset, dirfd(devices), entry->d_name, O_NOFOLLOW, COMMAND_DEVICE);
    }
    closedir(devices);
    return added;
}

/* A read path must be the canonical name of a regular file or, but for a document, a directory:
 * no component may be a symbolic link, so a backup or ancestor swapped for a link after
 * the caller resolved it is refused. */
static int command_pin_read(const char *path, enum command_input input)
{
    struct open_how how;
    memset(&how, 0, sizeof(how));
    how.flags = O_PATH | O_CLOEXEC;
    how.resolve = RESOLVE_NO_SYMLINKS | RESOLVE_NO_MAGICLINKS;
    int path_fd = (int)syscall(SYS_openat2, AT_FDCWD, path, &how, sizeof(how));
    struct stat status;
    if (path_fd >= 0 && (fstat(path_fd, &status) != 0
                         || (!S_ISREG(status.st_mode) && (input == COMMAND_DOCUMENT || !S_ISDIR(status.st_mode))))) {
        close(path_fd);
        errno = EINVAL;
        return -1;
    }
    return path_fd;
}

/* RLIMIT_DATA does not count shared anonymous memory, which the filter refuses. A lower
 * hard limit of the caller stays. */
static int command_limit(int resource, rlim_t bytes)
{
    struct rlimit limit;
    if (getrlimit(resource, &limit) != 0) return 0;
    if (limit.rlim_max > bytes) limit.rlim_max = bytes;
    limit.rlim_cur = limit.rlim_max;
    return setrlimit(resource, &limit) == 0;
}

/* Restricts the calling thread, and every process it executes, to reading beneath the
 * read paths and the system paths, executing beneath /usr, writing beneath the write
 * directories and the listed devices, and no TCP or signals or abstract sockets outside
 * the domain where the kernel offers those restrictions. `abi` is the kernel's Landlock
 * version. For a disc, device ioctls stay unhandled: VA-API needs them on the render
 * node. For a document and a script, the limits, with files of at most `file_bytes`, and the syscall
 * filter follow. Returns NULL once all of it is in force, or the step that failed with errno set. */
static const char *command_confine(int abi, enum command_input input, const char *const *reads, size_t read_count,
                                   const char *const *writes, size_t write_count, rlim_t file_bytes)
{
    if (abi < 3) {
        errno = abi < 0 ? errno : EOPNOTSUPP;
        return "Landlock ABI 3 or newer is required";
    }
    struct landlock_ruleset_attr attributes;
    memset(&attributes, 0, sizeof(attributes));
    attributes.handled_access_fs = LANDLOCK_ACCESS_FS_EXECUTE | LANDLOCK_ACCESS_FS_WRITE_FILE
            | LANDLOCK_ACCESS_FS_READ_FILE | LANDLOCK_ACCESS_FS_READ_DIR
            | LANDLOCK_ACCESS_FS_REMOVE_DIR | LANDLOCK_ACCESS_FS_REMOVE_FILE
            | LANDLOCK_ACCESS_FS_MAKE_CHAR | LANDLOCK_ACCESS_FS_MAKE_DIR
            | LANDLOCK_ACCESS_FS_MAKE_REG | LANDLOCK_ACCESS_FS_MAKE_SOCK
            | LANDLOCK_ACCESS_FS_MAKE_FIFO | LANDLOCK_ACCESS_FS_MAKE_BLOCK
            | LANDLOCK_ACCESS_FS_MAKE_SYM | LANDLOCK_ACCESS_FS_REFER
            | LANDLOCK_ACCESS_FS_TRUNCATE;
#ifdef LANDLOCK_ACCESS_NET_BIND_TCP
    if (abi >= 4) attributes.handled_access_net = LANDLOCK_ACCESS_NET_BIND_TCP | LANDLOCK_ACCESS_NET_CONNECT_TCP;
#endif
#ifdef LANDLOCK_SCOPE_SIGNAL
    if (abi >= 6) attributes.scoped = LANDLOCK_SCOPE_SIGNAL | LANDLOCK_SCOPE_ABSTRACT_UNIX_SOCKET;
#endif
    int ruleset = (int)syscall(SYS_landlock_create_ruleset, &attributes, sizeof(attributes), 0);
    if (ruleset < 0) return "the Landlock ruleset could not be created";
    const char *failure = NULL;
    for (size_t index = 0; !failure && index < read_count; ++index) {
        int path_fd = command_pin_read(reads[index], input);
        if (path_fd < 0) {
            failure = input == COMMAND_DOCUMENT ? "a read path is not a canonical regular file"
                                                : "a read path is not a canonical regular file or directory";
        } else {
            if (!command_add_rule(ruleset, path_fd, COMMAND_READ)) failure = "a read path could not be granted";
            close(path_fd);
        }
    }
    for (size_t index = 0; !failure && index < write_count; ++index) {
        int path_fd = open(writes[index], O_PATH | O_DIRECTORY | O_CLOEXEC);
        if (path_fd < 0) {
            failure = "a write path is not a directory";
        } else {
            if (!command_add_rule(ruleset, path_fd, COMMAND_WRITE)) failure = "a write path could not be granted";
            close(path_fd);
        }
    }
    const struct command_system_path *system_paths = input == COMMAND_DISC ? command_disc_paths : command_document_paths;
    const size_t system_count = input == COMMAND_DISC ? sizeof(command_disc_paths) / sizeof(command_disc_paths[0])
                                                      : sizeof(command_document_paths) / sizeof(command_document_paths[0]);
    for (size_t index = 0; !failure && index < system_count; ++index) {
        if (!command_add_optional(ruleset, AT_FDCWD, system_paths[index].path, 0, system_paths[index].access)) {
            failure = "a system path could not be granted";
        }
    }
    if (!failure && input == COMMAND_DISC && !command_add_nvidia(ruleset)) failure = "the NVIDIA device nodes could not be granted";
    if (!failure && (prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0) != 0
                     || syscall(SYS_landlock_restrict_self, ruleset, 0) != 0)) {
        failure = "the Landlock domain could not be entered";
    }
    int error = errno;
    close(ruleset);
    errno = error;
    if (failure || input == COMMAND_DISC) return failure;
    if (!command_limit(RLIMIT_DATA, COMMAND_DOCUMENT_DATA_BYTES)
        || !command_limit(RLIMIT_FSIZE, file_bytes ? file_bytes : COMMAND_DOCUMENT_FILE_BYTES)) {
        return "the memory and file size limits could not be set";
    }
    return filter_syscalls() ? NULL : "the syscall filter could not be installed";
}

static int command_usage(const char *name)
{
    fprintf(stderr, "Usage: %s confine [" COMMAND_DOCUMENT_OPTION "] (--read ABSOLUTE_PATH | --write ABSOLUTE_DIRECTORY)... -- PROGRAM [ARGUMENT]...\n", name);
    return 2;
}

/* The `confine` mode. It closes inherited descriptors above standard error, confines
 * itself and executes PROGRAM, which must be one of `programs`, with the arguments that
 * follow it. Invalid arguments return 2; a confinement or execution failure returns 1
 * before PROGRAM runs. */
static int command_run(int argc, char **argv, const struct command_program *programs, size_t program_count)
{
    const char *reads[COMMAND_PATHS_MAX];
    const char *writes[COMMAND_PATHS_MAX];
    size_t read_count = 0;
    size_t write_count = 0;
    const int is_document = argc > 2 && strcmp(argv[2], COMMAND_DOCUMENT_OPTION) == 0;
    int index = is_document ? 3 : 2;
    while (index + 1 < argc && strcmp(argv[index], "--") != 0) {
        const int is_read = strcmp(argv[index], "--read") == 0;
        if ((!is_read && strcmp(argv[index], "--write") != 0) || argv[index + 1][0] != '/'
            || (is_read ? read_count : write_count) == COMMAND_PATHS_MAX) {
            return command_usage(argv[0]);
        }
        if (is_read) {
            reads[read_count++] = argv[index + 1];
        } else {
            writes[write_count++] = argv[index + 1];
        }
        index += 2;
    }
    if (read_count == 0 || index + 1 >= argc || strcmp(argv[index], "--") != 0) return command_usage(argv[0]);
    const struct command_program *program = NULL;
    for (size_t candidate = 0; !program && candidate < program_count; ++candidate) {
        if (strcmp(argv[index + 1], programs[candidate].path) == 0) program = &programs[candidate];
    }
    if (!program) return command_usage(argv[0]);
    if (syscall(SYS_close_range, 3U, UINT_MAX, 0) != 0) {
        fprintf(stderr, "Confined media command failed: inherited descriptors could not be closed\n");
        return 1;
    }
    /* Before the filter, which refuses setpriority. */
    if (program->background && setpriority(PRIO_PROCESS, 0, COMMAND_BACKGROUND_NICENESS) != 0) {
        fprintf(stderr, "Confined media command failed: the priority could not be lowered: %s\n", strerror(errno));
        return 1;
    }
    const char *failure = command_confine(landlock_abi(), is_document ? COMMAND_DOCUMENT : program->input,
                                          reads, read_count, writes, write_count, program->file_bytes);
    if (failure) {
        fprintf(stderr, "Confined media command failed: %s: %s\n", failure, strerror(errno));
        return 1;
    }
    execv(program->path, argv + index + 1);
    fprintf(stderr, "Confined media command failed: %s could not be executed: %s\n", program->path, strerror(errno));
    return 1;
}

#endif
