#ifndef BAANDER_DISC_CONFINEMENT_H
#define BAANDER_DISC_CONFINEMENT_H

#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <linux/audit.h>
#include <linux/filter.h>
#include <linux/landlock.h>
#include <linux/openat2.h>
#include <linux/sched.h>
#include <linux/seccomp.h>
#include <stddef.h>
#include <stdint.h>
#include <string.h>
#include <sys/mman.h>
#include <sys/prctl.h>
#include <sys/stat.h>
#include <sys/syscall.h>
#include <unistd.h>

#ifndef LANDLOCK_ACCESS_FS_TRUNCATE
#define LANDLOCK_ACCESS_FS_TRUNCATE (1ULL << 14)
#endif
#ifndef F_SETSIG
#define F_SETSIG 10
#endif
#ifndef F_SETOWN_EX
#define F_SETOWN_EX 15
#endif

static inline int open_source(const char *root, const char *relative)
{
    if (!relative) return open(root, O_PATH | O_CLOEXEC);
    if (root[0] != '/' || relative[0] == '/' || relative[0] == '\0') {
        errno = EINVAL;
        return -1;
    }
    int root_fd = open(root, O_PATH | O_DIRECTORY | O_CLOEXEC);
    if (root_fd < 0) return -1;
    struct open_how how;
    memset(&how, 0, sizeof(how));
    how.flags = O_PATH | O_CLOEXEC;
    how.resolve = RESOLVE_BENEATH | RESOLVE_NO_MAGICLINKS;
    int source_fd = (int)syscall(SYS_openat2, root_fd, relative, &how, sizeof(how));
    int error = errno;
    close(root_fd);
    errno = error;
    return source_fd;
}

static int landlock_abi(void)
{
    return (int)syscall(SYS_landlock_create_ruleset, NULL, 0, LANDLOCK_CREATE_RULESET_VERSION);
}

/* Landlock ABI 6 confines signals to the sandbox's own domain. Older kernels and
 * headers leave signals to the syscall filter alone. */
static void scope_signals(struct landlock_ruleset_attr *rules, int abi)
{
#ifdef LANDLOCK_SCOPE_SIGNAL
    if (abi >= 6) rules->scoped = LANDLOCK_SCOPE_SIGNAL;
#else
    (void)rules;
    (void)abi;
#endif
}

/* The filter refuses kill, tkill, rt_sigqueueinfo, rt_tgsigqueueinfo and
 * pidfd_send_signal whatever their target, and fcntl's F_SETOWN, F_SETOWN_EX and
 * F_SETSIG, which would aim SIGIO at another process. tgkill stays open within the
 * calling process's own thread group: glibc's raise, abort and pthread_kill use it,
 * and the JVM signals its own threads through them. Argument checks compare the low
 * 32 bits, which is all the kernel reads of a pid_t or int.
 *
 * The kernel lets a process change the limits, scheduling and priorities of any
 * process of its user, and Landlock does not mediate those calls. prlimit64 passes
 * only for target 0 or the caller itself, which glibc's getrlimit and setrlimit and
 * the JVM use. The scheduling, affinity, priority and I/O priority setters are
 * refused whatever the target: target 0 of setpriority and ioprio_set selects the
 * caller's whole process group or user. Directory watches are refused. So are SysV
 * IPC objects, memfd files and shared anonymous or grow-down mappings: RLIMIT_DATA
 * does not count them, and a SysV object outlives the process. fallocate fails with
 * EOPNOTSUPP, on which glibc's posix_fallocate writes instead, so space reserved
 * past a file's size cannot escape RLIMIT_FSIZE.
 *
 * A confined process cannot create another: fork and vfork are refused where the
 * architecture has them, clone passes only with CLONE_THREAD in its flags, and
 * clone3 is answered with ENOSYS, on which glibc falls back to clone. Threads keep
 * working; a JVM needs no processes. prctl refuses only PR_SET_PDEATHSIG, so a
 * process that set the signal before confinement, as the runtimes do, cannot shed
 * or change it and dies with its parent; thread names and the other prctl options
 * stay open. */
static int filter_syscalls(void)
{
#if defined(__x86_64__)
#define DISC_AUDIT_ARCH AUDIT_ARCH_X86_64
#elif defined(__aarch64__)
#define DISC_AUDIT_ARCH AUDIT_ARCH_AARCH64
#else
#error The disc probe seccomp filter requires an audited syscall architecture
#endif
#if __BYTE_ORDER__ != __ORDER_LITTLE_ENDIAN__
#error The disc probe seccomp filter reads the low half of syscall arguments first
#endif
#define DENY_SYSCALL(number) \
    BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, (number), 0, 1), \
    BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | EPERM)
#define LOAD_ARGUMENT(index) \
    BPF_STMT(BPF_LD | BPF_W | BPF_ABS, offsetof(struct seccomp_data, args) + (index) * sizeof(__u64))
    const __u32 self = (__u32)getpid();
    struct sock_filter instructions[] = {
        BPF_STMT(BPF_LD | BPF_W | BPF_ABS, offsetof(struct seccomp_data, arch)),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, DISC_AUDIT_ARCH, 1, 0),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_KILL_PROCESS),
        BPF_STMT(BPF_LD | BPF_W | BPF_ABS, offsetof(struct seccomp_data, nr)),
#if defined(__x86_64__)
        BPF_JUMP(BPF_JMP | BPF_JGE | BPF_K, 0x40000000U, 0, 1),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | EPERM),
#endif
        DENY_SYSCALL(SYS_socket),
        DENY_SYSCALL(SYS_socketpair),
        DENY_SYSCALL(SYS_connect),
        DENY_SYSCALL(SYS_bind),
        DENY_SYSCALL(SYS_listen),
        DENY_SYSCALL(SYS_accept),
        DENY_SYSCALL(SYS_accept4),
        DENY_SYSCALL(SYS_sendto),
        DENY_SYSCALL(SYS_sendmsg),
        DENY_SYSCALL(SYS_sendmmsg),
        DENY_SYSCALL(SYS_recvfrom),
        DENY_SYSCALL(SYS_recvmsg),
        DENY_SYSCALL(SYS_recvmmsg),
        DENY_SYSCALL(SYS_io_uring_setup),
        DENY_SYSCALL(SYS_ptrace),
        DENY_SYSCALL(SYS_process_vm_readv),
        DENY_SYSCALL(SYS_process_vm_writev),
        DENY_SYSCALL(SYS_ioctl),
        DENY_SYSCALL(SYS_fchmod),
        DENY_SYSCALL(SYS_fchmodat),
#ifdef SYS_fchmodat2
        DENY_SYSCALL(SYS_fchmodat2),
#endif
#ifdef SYS_chmod
        DENY_SYSCALL(SYS_chmod),
#endif
        DENY_SYSCALL(SYS_fchown),
        DENY_SYSCALL(SYS_fchownat),
#ifdef SYS_chown
        DENY_SYSCALL(SYS_chown),
        DENY_SYSCALL(SYS_lchown),
#endif
        DENY_SYSCALL(SYS_utimensat),
#ifdef SYS_utime
        DENY_SYSCALL(SYS_utime),
        DENY_SYSCALL(SYS_utimes),
        DENY_SYSCALL(SYS_futimesat),
#endif
        DENY_SYSCALL(SYS_setxattr),
        DENY_SYSCALL(SYS_lsetxattr),
        DENY_SYSCALL(SYS_fsetxattr),
        DENY_SYSCALL(SYS_removexattr),
        DENY_SYSCALL(SYS_lremovexattr),
        DENY_SYSCALL(SYS_fremovexattr),
        DENY_SYSCALL(SYS_kill),
        DENY_SYSCALL(SYS_tkill),
        DENY_SYSCALL(SYS_rt_sigqueueinfo),
        DENY_SYSCALL(SYS_rt_tgsigqueueinfo),
#ifdef SYS_pidfd_send_signal
        DENY_SYSCALL(SYS_pidfd_send_signal),
#endif
#ifdef SYS_fork
        DENY_SYSCALL(SYS_fork),
#endif
#ifdef SYS_vfork
        DENY_SYSCALL(SYS_vfork),
#endif
        DENY_SYSCALL(SYS_sched_setaffinity),
        DENY_SYSCALL(SYS_sched_setscheduler),
        DENY_SYSCALL(SYS_sched_setattr),
        DENY_SYSCALL(SYS_sched_setparam),
        DENY_SYSCALL(SYS_setpriority),
        DENY_SYSCALL(SYS_ioprio_set),
#ifdef SYS_inotify_init
        DENY_SYSCALL(SYS_inotify_init),
#endif
        DENY_SYSCALL(SYS_inotify_init1),
        DENY_SYSCALL(SYS_inotify_add_watch),
        DENY_SYSCALL(SYS_fanotify_init),
        DENY_SYSCALL(SYS_shmget),
        DENY_SYSCALL(SYS_msgget),
        DENY_SYSCALL(SYS_semget),
        DENY_SYSCALL(SYS_memfd_create),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, SYS_fallocate, 0, 1),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | EOPNOTSUPP),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, SYS_clone3, 0, 1),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | ENOSYS),
        /* Each block below returns on its own syscall, so loading an argument
         * never leaves a later check comparing it as a syscall number. */
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, SYS_fcntl, 0, 6),
        LOAD_ARGUMENT(1),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, F_SETOWN, 2, 0),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, F_SETOWN_EX, 1, 0),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, F_SETSIG, 0, 1),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | EPERM),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ALLOW),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, SYS_tgkill, 0, 4),
        LOAD_ARGUMENT(0),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, self, 1, 0),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | EPERM),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ALLOW),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, SYS_prlimit64, 0, 5),
        LOAD_ARGUMENT(0),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, 0, 2, 0),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, self, 1, 0),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | EPERM),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ALLOW),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, SYS_mmap, 0, 6),
        LOAD_ARGUMENT(3),
        BPF_JUMP(BPF_JMP | BPF_JSET | BPF_K, MAP_GROWSDOWN, 2, 0),
        BPF_STMT(BPF_ALU | BPF_AND | BPF_K, MAP_SHARED | MAP_ANONYMOUS),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, MAP_SHARED | MAP_ANONYMOUS, 0, 1),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | EPERM),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ALLOW),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, SYS_clone, 0, 4),
        LOAD_ARGUMENT(0),
        BPF_JUMP(BPF_JMP | BPF_JSET | BPF_K, CLONE_THREAD, 1, 0),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | EPERM),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ALLOW),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, SYS_prctl, 0, 4),
        LOAD_ARGUMENT(0),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, PR_SET_PDEATHSIG, 0, 1),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | EPERM),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ALLOW),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ALLOW),
    };
#undef LOAD_ARGUMENT
#undef DENY_SYSCALL
#undef DISC_AUDIT_ARCH
    struct sock_fprog filter = {
        .len = (unsigned short)(sizeof(instructions) / sizeof(instructions[0])),
        .filter = instructions,
    };
    return prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0) == 0
        && prctl(PR_SET_SECCOMP, SECCOMP_MODE_FILTER, &filter) == 0;
}

/* Landlock pins the selected inode. The descriptor path also keeps later library
 * opens on that inode when its original pathname is replaced during the probe. */
static inline int restrict_source(int source_fd, const struct stat *source)
{
    int abi = landlock_abi();
    if (abi < 3) return 0;
    struct landlock_ruleset_attr rules;
    memset(&rules, 0, sizeof(rules));
    rules.handled_access_fs = LANDLOCK_ACCESS_FS_EXECUTE | LANDLOCK_ACCESS_FS_WRITE_FILE
            | LANDLOCK_ACCESS_FS_READ_FILE | LANDLOCK_ACCESS_FS_READ_DIR
            | LANDLOCK_ACCESS_FS_REMOVE_DIR | LANDLOCK_ACCESS_FS_REMOVE_FILE
            | LANDLOCK_ACCESS_FS_MAKE_CHAR | LANDLOCK_ACCESS_FS_MAKE_DIR
            | LANDLOCK_ACCESS_FS_MAKE_REG | LANDLOCK_ACCESS_FS_MAKE_SOCK
            | LANDLOCK_ACCESS_FS_MAKE_FIFO | LANDLOCK_ACCESS_FS_MAKE_BLOCK
            | LANDLOCK_ACCESS_FS_MAKE_SYM | LANDLOCK_ACCESS_FS_REFER
            | LANDLOCK_ACCESS_FS_TRUNCATE;
    scope_signals(&rules, abi);
    int rules_fd = (int)syscall(SYS_landlock_create_ruleset, &rules, sizeof(rules), 0);
    if (rules_fd < 0) return 0;
    struct landlock_path_beneath_attr path = {
        .allowed_access = LANDLOCK_ACCESS_FS_READ_FILE
            | (S_ISDIR(source->st_mode) ? LANDLOCK_ACCESS_FS_READ_DIR : 0),
        .parent_fd = source_fd,
    };
    int valid = syscall(SYS_landlock_add_rule, rules_fd,
                        LANDLOCK_RULE_PATH_BENEATH, &path, 0) == 0
        && prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0) == 0
        && syscall(SYS_landlock_restrict_self, rules_fd, 0) == 0;
    close(rules_fd);
    return valid;
}

static inline int confine_source(int source_fd, const struct stat *source)
{
    return restrict_source(source_fd, source) && filter_syscalls();
}

#endif
