#define _GNU_SOURCE
#include "../src/command_confinement.h"

#include <arpa/inet.h>
#include <assert.h>
#include <linux/filter.h>
#include <linux/seccomp.h>
#include <netinet/in.h>
#include <signal.h>
#include <stdarg.h>
#include <stdlib.h>
#include <sys/socket.h>
#include <sys/un.h>
#include <sys/wait.h>

/* The checks run the confine mode with a shell and cat in place of FFmpeg, so writes,
 * renames and executions can be tried from inside the domain. */
static const char *const test_programs[] = {"/usr/bin/sh", "/usr/bin/cat"};

static char root[] = "/tmp/baander-command-confinement-XXXXXX";
/* Short enough that every name built from them fits PATH_MAX. */
#define FIXTURE_PATH 512
static char backup[FIXTURE_PATH], member[FIXTURE_PATH], sibling[FIXTURE_PATH], escape[FIXTURE_PATH], outside[FIXTURE_PATH];
static char elsewhere[FIXTURE_PATH], moved[FIXTURE_PATH], out[FIXTURE_PATH], backup_link[FIXTURE_PATH], root_link[FIXTURE_PATH];

static char *format(const char *pattern, ...)
{
    static char buffers[8][PATH_MAX * 2];
    static int next;
    char *buffer = buffers[next++ % 8];
    va_list arguments;
    va_start(arguments, pattern);
    vsnprintf(buffer, sizeof(buffers[0]), pattern, arguments);
    va_end(arguments);
    return buffer;
}

static void write_file(const char *path, const char *content, mode_t mode)
{
    int descriptor = open(path, O_WRONLY | O_CREAT | O_EXCL, mode);
    assert(descriptor >= 0);
    assert(write(descriptor, content, strlen(content)) == (ssize_t)strlen(content));
    assert(close(descriptor) == 0);
}

static void copy_file(const char *from, const char *to)
{
    int source = open(from, O_RDONLY);
    int target = open(to, O_WRONLY | O_CREAT | O_EXCL, 0755);
    assert(source >= 0 && target >= 0);
    char buffer[65536];
    ssize_t length;
    while ((length = read(source, buffer, sizeof(buffer))) > 0) assert(write(target, buffer, (size_t)length) == length);
    assert(length == 0 && close(source) == 0 && close(target) == 0);
}

static int exit_status(pid_t child)
{
    int status;
    assert(child > 0 && waitpid(child, &status, 0) == child);
    return WIFEXITED(status) ? WEXITSTATUS(status) : 128 + WTERMSIG(status);
}

/* Runs the confine mode in a child, or the binary at `binary` when it is set, with a
 * NULL-terminated argument list after `confine`. Standard output is captured into
 * `output`; `inherited` is placed at descriptor 9 without close-on-exec. */
static int run(const char *binary, const char *const *arguments, char *output, size_t output_size, int inherited)
{
    int pipe_fds[2];
    assert(pipe(pipe_fds) == 0);
    pid_t child = fork();
    if (child == 0) {
        char *argv[64] = {(char *)"baander-disc-menu", (char *)"confine"};
        int argc = 2;
        while (arguments[argc - 2]) {
            argv[argc] = (char *)arguments[argc - 2];
            ++argc;
        }
        argv[argc] = NULL;
        if (dup2(pipe_fds[1], STDOUT_FILENO) < 0) _exit(120);
        if (inherited >= 0 && dup2(inherited, 9) < 0) _exit(121);
        if (binary) {
            argv[0] = (char *)binary;
            execv(binary, argv);
            _exit(122);
        }
        _exit(command_run(argc, argv, test_programs, 2));
    }
    assert(close(pipe_fds[1]) == 0);
    size_t length = 0;
    ssize_t chunk;
    char discard[256];
    while ((chunk = read(pipe_fds[0], output && length + 1 < output_size ? output + length : discard,
                         output && length + 1 < output_size ? output_size - length - 1 : sizeof(discard))) > 0) {
        if (output && length + 1 < output_size) length += (size_t)chunk;
    }
    if (output) output[length] = '\0';
    assert(close(pipe_fds[0]) == 0);
    return exit_status(child);
}

static int shell(const char *script)
{
    const char *arguments[] = {"--read", backup, "--write", out, "--", "/usr/bin/sh", "-c", script, NULL};
    return run(NULL, arguments, NULL, 0, -1);
}

static void check_reads(void)
{
    char output[64];
    const char *inside[] = {"--read", backup, "--", "/usr/bin/cat", member, NULL};
    assert(run(NULL, inside, output, sizeof(output), -1) == 0 && strcmp(output, "disc") == 0);
    const char *link[] = {"--read", backup, "--", "/usr/bin/cat", escape, NULL};
    assert(run(NULL, link, NULL, 0, -1) != 0);
    const char *other[] = {"--read", backup, "--", "/usr/bin/cat", outside, NULL};
    assert(run(NULL, other, NULL, 0, -1) != 0);
    /* An ISO backup is one file: its siblings stay closed. */
    const char *image[] = {"--read", member, "--", "/usr/bin/cat", member, NULL};
    assert(run(NULL, image, output, sizeof(output), -1) == 0 && strcmp(output, "disc") == 0);
    const char *image_sibling[] = {"--read", member, "--", "/usr/bin/cat", sibling, NULL};
    assert(run(NULL, image_sibling, NULL, 0, -1) != 0);
    /* A read path, or any ancestor, that is a link is refused before the program runs. */
    const char *linked[] = {"--read", backup_link, "--", "/usr/bin/sh", "-c", "exit 7", NULL};
    assert(run(NULL, linked, NULL, 0, -1) == 1);
    const char *linked_ancestor[] = {"--read", format("%s/backup", root_link), "--", "/usr/bin/sh", "-c", "exit 7", NULL};
    assert(run(NULL, linked_ancestor, NULL, 0, -1) == 1);
    const char *missing[] = {"--read", format("%s/missing", root), "--", "/usr/bin/sh", "-c", "exit 7", NULL};
    assert(run(NULL, missing, NULL, 0, -1) == 1);
}

static void check_writes_and_execution(void)
{
    assert(shell(format("echo a > %1$s/f && echo b > %1$s/f && mv %1$s/f %1$s/g && rm %1$s/g", out)) == 0);
    assert(shell(format("echo a > %s/new", backup)) != 0);
    assert(shell(format("echo a > %s/new", root)) != 0);
    assert(shell(format("mkdir %s/directory", out)) != 0);
    assert(shell(format("ln -s %s %s/link", member, out)) != 0);
    assert(shell("echo a > /dev/null") == 0);
    if (access("/dev/shm", F_OK) == 0) assert(shell("echo a > /dev/shm/baander-command-confinement") != 0);
    /* The copy runs outside the domain, so the refusal inside it is the domain's. */
    char copy[PATH_MAX];
    snprintf(copy, sizeof(copy), "%s/cat", out);
    copy_file("/usr/bin/cat", copy);
    pid_t child = fork();
    if (child == 0) {
        int null = open("/dev/null", O_WRONLY);
        if (null < 0 || dup2(null, STDOUT_FILENO) < 0) _exit(120);
        execl(copy, copy, member, (char *)NULL);
        _exit(121);
    }
    assert(exit_status(child) == 0);
    assert(shell(format("%s %s", copy, member)) != 0);
    assert(unlink(copy) == 0);
}

static void check_arguments(void)
{
    const char *relative[] = {"--read", "backup", "--", "/usr/bin/sh", "-c", "exit 7", NULL};
    const char *no_read[] = {"--write", out, "--", "/usr/bin/sh", "-c", "exit 7", NULL};
    const char *no_separator[] = {"--read", backup, "/usr/bin/sh", "-c", "exit 7", NULL};
    const char *no_program[] = {"--read", backup, "--", NULL};
    const char *unknown_option[] = {"--exec", backup, "--", "/usr/bin/sh", "-c", "exit 7", NULL};
    const char *other_program[] = {"--read", backup, "--", "/usr/bin/true", NULL};
    const char *too_many[] = {"--read", backup, "--read", backup, "--read", backup, "--read", backup, "--read", backup,
                              "--read", backup, "--read", backup, "--read", backup, "--read", backup,
                              "--", "/usr/bin/sh", "-c", "exit 7", NULL};
    assert(run(NULL, relative, NULL, 0, -1) == 2);
    assert(run(NULL, no_read, NULL, 0, -1) == 2);
    assert(run(NULL, no_separator, NULL, 0, -1) == 2);
    assert(run(NULL, no_program, NULL, 0, -1) == 2);
    assert(run(NULL, unknown_option, NULL, 0, -1) == 2);
    assert(run(NULL, other_program, NULL, 0, -1) == 2);
    assert(run(NULL, too_many, NULL, 0, -1) == 2);
    const char *program_exit[] = {"--read", backup, "--", "/usr/bin/sh", "-c", "exit 7", NULL};
    assert(run(NULL, program_exit, NULL, 0, -1) == 7);
}

static void check_inherited_descriptors(void)
{
    int descriptor = open(member, O_RDONLY);
    assert(descriptor >= 0);
    const char *arguments[] = {"--read", backup, "--", "/usr/bin/sh", "-c", "cat <&9", NULL};
    assert(run(NULL, arguments, NULL, 0, descriptor) != 0);
    assert(close(descriptor) == 0);
}

/* Without Landlock the command is refused, as the metadata reader and the menu runtime
 * refuse to open a disc: the filter makes landlock_create_ruleset report ENOSYS. */
static void check_missing_landlock(void)
{
    pid_t child = fork();
    if (child == 0) {
        struct sock_filter instructions[] = {
            BPF_STMT(BPF_LD | BPF_W | BPF_ABS, offsetof(struct seccomp_data, nr)),
            BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, SYS_landlock_create_ruleset, 0, 1),
            BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | ENOSYS),
            BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ALLOW),
        };
        struct sock_fprog filter = {(unsigned short)(sizeof(instructions) / sizeof(instructions[0])), instructions};
        if (prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0) != 0 || prctl(PR_SET_SECCOMP, SECCOMP_MODE_FILTER, &filter) != 0) _exit(120);
        const char *arguments[] = {"--read", backup, "--", "/usr/bin/sh", "-c", "exit 7", NULL};
        _exit(run(NULL, arguments, NULL, 0, -1));
    }
    assert(exit_status(child) == 1);
}

/* The race itself: the backup is renamed and its name made a link to another folder
 * after the domain is in force. The pinned inode stays readable under its new name, and
 * the name now leads outside it. */
static void check_replaced_backup(void)
{
    int ready[2], swapped[2];
    assert(pipe(ready) == 0 && pipe(swapped) == 0);
    pid_t child = fork();
    if (child == 0) {
        const char *reads[] = {backup};
        if (command_confine(reads, 1, NULL, 0)) _exit(120);
        char byte = 0;
        if (write(ready[1], &byte, 1) != 1 || read(swapped[0], &byte, 1) != 1) _exit(121);
        errno = 0;
        if (open(member, O_RDONLY) != -1 || errno != EACCES) _exit(122);
        int moved_member = open(format("%s/member", moved), O_RDONLY);
        _exit(moved_member >= 0 ? 0 : 123);
    }
    char byte = 0;
    assert(read(ready[0], &byte, 1) == 1);
    assert(rename(backup, moved) == 0 && symlink(elsewhere, backup) == 0);
    assert(write(swapped[1], &byte, 1) == 1);
    assert(exit_status(child) == 0);
    assert(unlink(backup) == 0 && rename(moved, backup) == 0);
    assert(close(ready[0]) == 0 && close(ready[1]) == 0 && close(swapped[0]) == 0 && close(swapped[1]) == 0);
}

static void check_process_boundary(int abi)
{
    int tcp = socket(AF_INET, SOCK_STREAM, 0);
    struct sockaddr_in loopback;
    memset(&loopback, 0, sizeof(loopback));
    loopback.sin_family = AF_INET;
    loopback.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    socklen_t length = sizeof(loopback);
    assert(tcp >= 0 && bind(tcp, (struct sockaddr *)&loopback, sizeof(loopback)) == 0 && listen(tcp, 1) == 0);
    assert(getsockname(tcp, (struct sockaddr *)&loopback, &length) == 0);
    int abstract = socket(AF_UNIX, SOCK_STREAM, 0);
    struct sockaddr_un name;
    memset(&name, 0, sizeof(name));
    name.sun_family = AF_UNIX;
    int name_length = snprintf(name.sun_path + 1, sizeof(name.sun_path) - 1, "baander-command-confinement-%d", (int)getpid());
    socklen_t address_length = (socklen_t)(offsetof(struct sockaddr_un, sun_path) + 1 + (size_t)name_length);
    assert(abstract >= 0 && bind(abstract, (struct sockaddr *)&name, address_length) == 0 && listen(abstract, 1) == 0);
    const pid_t parent = getpid();
    pid_t child = fork();
    if (child == 0) {
        const char *reads[] = {backup};
        if (command_confine(reads, 1, NULL, 0)) _exit(120);
        int client = socket(AF_INET, SOCK_STREAM, 0);
        errno = 0;
        if (abi >= 4 && (client < 0 || connect(client, (struct sockaddr *)&loopback, sizeof(loopback)) != -1 || errno != EACCES)) _exit(121);
        int local = socket(AF_UNIX, SOCK_STREAM, 0);
        errno = 0;
        if (abi >= 6 && (local < 0 || connect(local, (struct sockaddr *)&name, address_length) != -1 || errno != EPERM)) _exit(122);
        errno = 0;
        if (abi >= 6 && (kill(parent, 0) != -1 || errno != EPERM)) _exit(123);
        if (kill(getpid(), 0) != 0) _exit(124);
        /* /proc is readable, but another process's environment needs ptrace access,
         * which a Landlock domain does not grant outside itself. */
        int status = open("/proc/self/status", O_RDONLY);
        if (status < 0) _exit(125);
        errno = 0;
        if (open(format("/proc/%d/environ", (int)parent), O_RDONLY) != -1 || errno != EACCES) _exit(126);
        _exit(0);
    }
    assert(exit_status(child) == 0);
    assert(close(tcp) == 0 && close(abstract) == 0);
}

/* The built binary runs FFmpeg itself: a raw frame inside the backup converts into the
 * write directory, while a member linked outside and an output outside are refused. */
static void check_binary(const char *binary)
{
    const char *only_media[] = {"--read", backup, "--", "/usr/bin/sh", "-c", "exit 7", NULL};
    assert(run(binary, only_media, NULL, 0, -1) == 2);
    if (access("/usr/bin/ffmpeg", X_OK) != 0) {
        puts("/usr/bin/ffmpeg is not installed: the FFmpeg run under confinement was not checked");
        return;
    }
    char frame[PATH_MAX], linked_frame[PATH_MAX], outside_frame[PATH_MAX], result[PATH_MAX];
    snprintf(frame, sizeof(frame), "%s/frame.raw", backup);
    snprintf(linked_frame, sizeof(linked_frame), "%s/linked.raw", backup);
    snprintf(outside_frame, sizeof(outside_frame), "%s/frame.raw", root);
    snprintf(result, sizeof(result), "%s/frame.raw", out);
    write_file(frame, "abcd", 0600);
    write_file(outside_frame, "wxyz", 0600);
    assert(symlink(outside_frame, linked_frame) == 0);
#define FFMPEG_FRAME(input, output) \
    {"--read", backup, "--write", out, "--", "/usr/bin/ffmpeg", "-nostdin", "-nostats", "-loglevel", "error", "-y", \
     "-f", "rawvideo", "-pixel_format", "gray", "-video_size", "2x2", "-i", (input), "-f", "rawvideo", (output), NULL}
    const char *convert[] = FFMPEG_FRAME(frame, result);
    assert(run(binary, convert, NULL, 0, -1) == 0);
    char content[8] = {0};
    int descriptor = open(result, O_RDONLY);
    assert(descriptor >= 0 && read(descriptor, content, sizeof(content)) == 4 && close(descriptor) == 0);
    assert(memcmp(content, "abcd", 4) == 0);
    const char *linked[] = FFMPEG_FRAME(linked_frame, format("%s/linked.raw", out));
    assert(run(binary, linked, NULL, 0, -1) != 0);
    assert(access(format("%s/linked.raw", out), F_OK) != 0);
    const char *escaping_output[] = FFMPEG_FRAME(frame, format("%s/written.raw", root));
    assert(run(binary, escaping_output, NULL, 0, -1) != 0);
    assert(access(format("%s/written.raw", root), F_OK) != 0);
#undef FFMPEG_FRAME
    assert(unlink(result) == 0 && unlink(frame) == 0 && unlink(linked_frame) == 0 && unlink(outside_frame) == 0);
}

int main(int argc, char **argv)
{
    assert(argc <= 2);
    assert(mkdtemp(root));
    snprintf(backup, sizeof(backup), "%s/backup", root);
    snprintf(member, sizeof(member), "%s/backup/member", root);
    snprintf(sibling, sizeof(sibling), "%s/backup/sibling", root);
    snprintf(escape, sizeof(escape), "%s/backup/escape", root);
    snprintf(outside, sizeof(outside), "%s/outside", root);
    snprintf(elsewhere, sizeof(elsewhere), "%s/elsewhere", root);
    snprintf(moved, sizeof(moved), "%s/moved", root);
    snprintf(out, sizeof(out), "%s/out", root);
    snprintf(backup_link, sizeof(backup_link), "%s/backup-link", root);
    snprintf(root_link, sizeof(root_link), "%s-link", root);
    assert(mkdir(backup, 0700) == 0 && mkdir(elsewhere, 0700) == 0 && mkdir(out, 0700) == 0);
    write_file(member, "disc", 0600);
    write_file(sibling, "disc", 0600);
    write_file(outside, "home", 0600);
    write_file(format("%s/member", elsewhere), "else", 0600);
    assert(symlink(outside, escape) == 0);
    assert(symlink(backup, backup_link) == 0);
    assert(symlink(root, root_link) == 0);

    const int abi = command_landlock_abi();
    check_arguments();
    check_reads();
    check_writes_and_execution();
    check_inherited_descriptors();
    check_missing_landlock();
    check_replaced_backup();
    check_process_boundary(abi);
    if (argc == 2) check_binary(argv[1]);
    if (abi < 4) puts("Landlock ABI below 4: TCP refusal not checked");
    if (abi < 6) puts("Landlock ABI below 6: signal and abstract socket scoping not checked");

    assert(unlink(root_link) == 0 && unlink(backup_link) == 0 && unlink(escape) == 0);
    assert(unlink(format("%s/member", elsewhere)) == 0 && unlink(outside) == 0 && unlink(sibling) == 0 && unlink(member) == 0);
    assert(rmdir(out) == 0 && rmdir(elsewhere) == 0 && rmdir(backup) == 0 && rmdir(root) == 0);
    printf("Confined media command checks passed (Landlock ABI %d)\n", abi);
    return 0;
}
