#define _GNU_SOURCE
#include "../src/confinement.h"
#include "filter_probes.h"

#include <assert.h>
#include <poll.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <sys/wait.h>

static void write_fixture(const char *path)
{
    int descriptor = open(path, O_WRONLY | O_CREAT | O_EXCL, 0600);
    assert(descriptor >= 0);
    assert(write(descriptor, "disc", 4) == 4);
    assert(close(descriptor) == 0);
}

static void expect_read(const char *path)
{
    char content[4];
    int descriptor = open(path, O_RDONLY);
    assert(descriptor >= 0);
    assert(read(descriptor, content, sizeof(content)) == sizeof(content));
    assert(memcmp(content, "disc", sizeof(content)) == 0);
    assert(close(descriptor) == 0);
}

static void expect_denied_open(const char *path, int flags)
{
    errno = 0;
    assert(open(path, flags, 0600) == -1);
    assert(errno == EACCES || errno == EPERM || errno == EXDEV);
}

static void expect_child(pid_t child)
{
    int status;
    assert(child > 0);
    assert(waitpid(child, &status, 0) == child);
    assert(WIFEXITED(status) && WEXITSTATUS(status) == 0);
}

static void check_directory(const char *root)
{
    int source_fd = open_source(root, "backup");
    struct stat source;
    assert(source_fd >= 0 && fstat(source_fd, &source) == 0);
    pid_t child = fork();
    if (child == 0) {
        assert(confine_source(source_fd, &source));
        char path[PATH_MAX];
        snprintf(path, sizeof(path), "/proc/self/fd/%d/member", source_fd);
        expect_read(path);
        expect_denied_open(path, O_WRONLY);
        expect_denied_open(path, O_RDONLY | O_TRUNC);
        errno = 0;
        assert(chmod(path, 0777) == -1 && errno == EPERM);
        snprintf(path, sizeof(path), "/proc/self/fd/%d/created", source_fd);
        expect_denied_open(path, O_CREAT | O_WRONLY);
        snprintf(path, sizeof(path), "/proc/self/fd/%d/escape", source_fd);
        expect_denied_open(path, O_RDONLY);
        snprintf(path, sizeof(path), "%s/outside", root);
        expect_denied_open(path, O_RDONLY);
        expect_denied_open("/etc/passwd", O_RDONLY);
        const int domains[] = {AF_INET, AF_INET6, AF_UNIX};
        for (size_t i = 0; i < sizeof(domains) / sizeof(domains[0]); i++) {
            errno = 0;
            assert(socket(domains[i], SOCK_STREAM, 0) == -1 && errno == EPERM);
        }
        int pair[2];
        errno = 0;
        assert(socketpair(AF_UNIX, SOCK_STREAM, 0, pair) == -1 && errno == EPERM);
        errno = 0;
        assert(syscall(SYS_io_uring_setup, 0, NULL) == -1 && errno == EPERM);
        _exit(0);
    }
    expect_child(child);
    assert(close(source_fd) == 0);
}

static volatile sig_atomic_t received;

static void count_signal(int signal)
{
    (void)signal;
    received++;
}

/* Signal 0 runs the kernel's permission check without delivering anything, so a
 * restriction that fails to hold never disturbs the test's parent. */
#define EXPECT_SIGNAL(call, refused) \
    do { \
        errno = 0; \
        long result = (call); \
        assert((refused) ? result == -1 && errno == EPERM : result == 0); \
    } while (0)

static void expect_signals(pid_t other, int pidfd, int refused)
{
    siginfo_t info;
    memset(&info, 0, sizeof(info));
    info.si_code = SI_QUEUE;
    info.si_pid = getpid();
    info.si_uid = getuid();
    EXPECT_SIGNAL(kill(other, 0), refused);
    EXPECT_SIGNAL(syscall(SYS_tkill, other, 0), refused);
    EXPECT_SIGNAL(syscall(SYS_tgkill, other, other, 0), refused);
    EXPECT_SIGNAL(syscall(SYS_rt_sigqueueinfo, other, 0, &info), refused);
    EXPECT_SIGNAL(syscall(SYS_rt_tgsigqueueinfo, other, other, 0, &info), refused);
    EXPECT_SIGNAL(syscall(SYS_pidfd_send_signal, pidfd, 0, NULL, 0), refused);
}

/* The process still signals itself and its own threads, as abort and the JVM do. */
static void expect_own_signals(void)
{
    received = 0;
    assert(signal(SIGUSR1, count_signal) != SIG_ERR);
    assert(raise(SIGUSR1) == 0 && received == 1);
    assert(syscall(SYS_tgkill, getpid(), gettid(), SIGUSR1) == 0 && received == 2);
}

enum signal_restriction { LANDLOCK_SCOPE, SYSCALL_FILTER, BOTH };

/* Each mechanism runs alone too, so one cannot hide a gap in the other. */
static void check_signals(const char *root, enum signal_restriction restriction)
{
    int source_fd = open_source(root, "backup");
    struct stat source;
    assert(source_fd >= 0 && fstat(source_fd, &source) == 0);
    int scoped = landlock_abi() >= 6;
    pid_t child = fork();
    if (child == 0) {
        pid_t parent = getppid();
        int pidfd = (int)syscall(SYS_pidfd_open, parent, 0);
        int pipe_fds[2];
        assert(pidfd >= 0 && pipe(pipe_fds) == 0);
        expect_signals(parent, pidfd, 0);
        int valid = restriction == LANDLOCK_SCOPE ? restrict_source(source_fd, &source)
            : restriction == SYSCALL_FILTER ? filter_syscalls()
            : confine_source(source_fd, &source);
        assert(valid);
        expect_signals(parent, pidfd, restriction != LANDLOCK_SCOPE || scoped);
        if (restriction != LANDLOCK_SCOPE) {
            EXPECT_SIGNAL(kill(getpid(), 0), 1);
            EXPECT_SIGNAL(fcntl(pipe_fds[0], F_SETOWN, parent), 1);
            EXPECT_SIGNAL(fcntl(pipe_fds[0], F_SETSIG, SIGKILL), 1);
            struct f_owner_ex owner = {.type = F_OWNER_PID, .pid = parent};
            EXPECT_SIGNAL(fcntl(pipe_fds[0], F_SETOWN_EX, &owner), 1);
            assert(fcntl(pipe_fds[0], F_GETFL) >= 0);
        }
        expect_own_signals();
        _exit(0);
    }
    expect_child(child);
    assert(close(source_fd) == 0);
}

/* The filter alone and under the Landlock rule: Landlock mediates none of these calls. */
static void check_other_processes(const char *root, enum signal_restriction restriction)
{
    int source_fd = open_source(root, "backup");
    struct stat source;
    assert(source_fd >= 0 && fstat(source_fd, &source) == 0);
    char scratch[PATH_MAX];
    snprintf(scratch, sizeof(scratch), "%s/preallocated", root);
    const pid_t sibling = probe_start_sibling();
    struct probe_state before, after;
    assert(sibling > 0 && probe_read_state(sibling, &before));
    pid_t child = fork();
    if (child == 0) {
        /* The runtime sets its death signal before it confines itself; the
         * probes below re-set the value it holds. */
        assert(prctl(PR_SET_PDEATHSIG, SIGKILL) == 0);
        int file_fd = open(scratch, O_RDWR | O_CREAT | O_EXCL | O_CLOEXEC, 0600);
        int watch_fd = inotify_init1(IN_CLOEXEC);
        assert(file_fd >= 0 && watch_fd >= 0);
        assert(probe_sibling_calls(sibling, &before, 0) == 0);
        assert(probe_memory_and_watches(0) == 0);
        assert(probe_descendants(0) == 0);
        assert(restriction == SYSCALL_FILTER ? filter_syscalls() : confine_source(source_fd, &source));
        _exit(probe_confined(sibling, &before, watch_fd, root, file_fd) == 0 ? 0 : 1);
    }
    expect_child(child);
    assert(probe_read_state(sibling, &after) && probe_same_state(&before, &after));
    probe_stop_sibling(sibling);
    assert(unlink(scratch) == 0);
    assert(close(source_fd) == 0);
}

/* The confined process dies with its parent: it set the parent-death signal
 * before confinement, the filter refuses to change it, and the kernel still
 * delivers it. The pipe's write end stays open only in the confined process, so
 * the read end reaches end of file once its parent's exit kills it. A failure
 * path writes one byte first, so the check cannot pass on a child that never
 * confined itself. */
static void check_parent_death(const char *root)
{
    int source_fd = open_source(root, "backup");
    struct stat source;
    assert(source_fd >= 0 && fstat(source_fd, &source) == 0);
    int pipe_fds[2];
    assert(pipe(pipe_fds) == 0);
    /* The middle process waits for the confined child to arm its death signal
     * before it exits: the scheduler orders nothing between forked siblings,
     * and a middle that exits first, as a loaded build can arrange, leaves
     * the signal aimed at the reaper, which never exits, so the child
     * survives the check that expects it dead. A child that fails writes the
     * failure's letter to the data pipe and exits without the ready byte, so
     * the middle exits non-zero. */
    int ready_fds[2];
    assert(pipe(ready_fds) == 0);
    pid_t middle = fork();
    if (middle == 0) {
        assert(close(pipe_fds[0]) == 0);
        pid_t confined = fork();
        if (confined == 0) {
            const pid_t parent = getppid();
            if (prctl(PR_SET_PDEATHSIG, SIGKILL) != 0 || getppid() != parent) {
                _exit(write(pipe_fds[1], "R", 1) == 1 ? 1 : 2);
            }
            if (!confine_source(source_fd, &source)) {
                _exit(write(pipe_fds[1], "C", 1) == 1 ? 1 : 2);
            }
            if (write(ready_fds[1], "S", 1) != 1) _exit(1);
            pause();
            _exit(0);
        }
        assert(confined > 0);
        assert(close(pipe_fds[1]) == 0);
        assert(close(ready_fds[1]) == 0);
        char ready;
        _exit(read(ready_fds[0], &ready, 1) == 1 ? 0 : 1);
    }
    assert(close(pipe_fds[1]) == 0);
    assert(close(ready_fds[1]) == 0);
    assert(close(ready_fds[0]) == 0);
    expect_child(middle);
    struct pollfd descriptor = {.fd = pipe_fds[0], .events = POLLIN};
    assert(poll(&descriptor, 1, 1000) == 1);
    char byte;
    assert(read(pipe_fds[0], &byte, 1) == 0);
    assert(close(pipe_fds[0]) == 0);
    assert(close(source_fd) == 0);
}

static void check_file_identity(const char *root)
{
    char original[PATH_MAX], moved[PATH_MAX];
    snprintf(original, sizeof(original), "%s/disc.iso", root);
    snprintf(moved, sizeof(moved), "%s/moved.iso", root);
    write_fixture(original);
    int source_fd = open_source(root, "disc.iso");
    struct stat source;
    assert(source_fd >= 0 && fstat(source_fd, &source) == 0);
    pid_t child = fork();
    if (child == 0) {
        assert(rename(original, moved) == 0);
        write_fixture(original);
        assert(confine_source(source_fd, &source));
        char path[64];
        snprintf(path, sizeof(path), "/proc/self/fd/%d", source_fd);
        expect_read(path);
        expect_read(moved);
        expect_denied_open(original, O_RDONLY);
        expect_denied_open(moved, O_WRONLY);
        _exit(0);
    }
    expect_child(child);
    assert(close(source_fd) == 0);
    assert(unlink(original) == 0);
    assert(unlink(moved) == 0);
}

/*
 * The menu runtime opens a backup by its path below the library root, often several
 * components deep. RESOLVE_BENEATH applies to every component: a link in the middle of the
 * path that leaves the root, absolute or through "..", is refused, and a link that stays
 * beneath the root still resolves.
 */
static void check_relative_paths(const char *root)
{
    char backup[PATH_MAX], linked[PATH_MAX], up[PATH_MAX], inner[PATH_MAX];
    snprintf(backup, sizeof(backup), "%s/backup", root);
    snprintf(linked, sizeof(linked), "%s/backup/linked", root);
    snprintf(up, sizeof(up), "%s/backup/up", root);
    snprintf(inner, sizeof(inner), "%s/backup/inner", root);
    assert(symlink(root, linked) == 0);
    assert(symlink("..", up) == 0);
    assert(symlink(".", inner) == 0);
    assert(open_source(backup, "linked/outside") == -1);
    assert(open_source(backup, "up/outside") == -1);
    int inner_fd = open_source(backup, "inner/member");
    assert(inner_fd >= 0 && close(inner_fd) == 0);
    int nested_fd = open_source(root, "backup/member");
    assert(nested_fd >= 0 && close(nested_fd) == 0);
    assert(unlink(linked) == 0);
    assert(unlink(up) == 0);
    assert(unlink(inner) == 0);
}

int main(void)
{
    char root[] = "/tmp/baander-disc-confinement-XXXXXX";
    assert(mkdtemp(root));
    char backup[PATH_MAX], member[PATH_MAX], outside[PATH_MAX], escape[PATH_MAX];
    snprintf(backup, sizeof(backup), "%s/backup", root);
    snprintf(member, sizeof(member), "%s/backup/member", root);
    snprintf(outside, sizeof(outside), "%s/outside", root);
    snprintf(escape, sizeof(escape), "%s/backup/escape", root);
    assert(mkdir(backup, 0700) == 0);
    write_fixture(member);
    write_fixture(outside);
    assert(symlink(outside, escape) == 0);
    assert(open_source(backup, "../outside") == -1);
    assert(open_source(backup, "escape") == -1);
    assert(open_source(root, outside) == -1);
    int root_fd = open_source(backup, ".");
    assert(root_fd >= 0 && close(root_fd) == 0);
    check_relative_paths(root);
    check_directory(root);
    check_file_identity(root);
    check_signals(root, SYSCALL_FILTER);
    check_signals(root, BOTH);
    check_signals(root, LANDLOCK_SCOPE);
    if (landlock_abi() < 6) puts("Landlock ABI below 6: signal scoping not checked");
    check_other_processes(root, SYSCALL_FILTER);
    check_other_processes(root, BOTH);
    check_parent_death(root);
    assert(unlink(escape) == 0);
    assert(unlink(member) == 0);
    assert(unlink(outside) == 0);
    assert(rmdir(backup) == 0);
    assert(rmdir(root) == 0);
    puts("Disc source confinement checks passed");
    return 0;
}
