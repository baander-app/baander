#define _GNU_SOURCE
#include "../src/confinement.h"

#include <assert.h>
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
    check_directory(root);
    check_file_identity(root);
    assert(unlink(escape) == 0);
    assert(unlink(member) == 0);
    assert(unlink(outside) == 0);
    assert(rmdir(backup) == 0);
    assert(rmdir(root) == 0);
    puts("Disc source confinement checks passed");
    return 0;
}
